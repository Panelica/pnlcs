<?php

namespace App\Models;

use App\Enums\ClientStatus;
use App\Services\Sms\WhatsappPhoneVerifier;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Client extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Whether we hold enough about this customer to issue them a valid invoice.
     *
     * Turkish law wants the buyer's identity on the invoice: a company needs
     * its trade title, tax office and tax number; a person needs their national
     * ID. Both need a postal address and a telephone. Asked once here so the
     * checkout, the client area and the API cannot disagree about whether a
     * customer is ready to order.
     *
     * @return array<int, string> The missing field names, empty when complete.
     */
    public function missingBillingIdentity(): array
    {
        // Which fields are asked for lives in App\Support\BillingIdentity: the
        // same list decides the stars on the admin forms, and two copies would
        // age apart.
        $missing = [];

        foreach (\App\Support\BillingIdentity::required($this->client_type) as $field) {
            if (trim((string) $this->{$field}) === '') {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    public function hasBillingIdentity(): bool
    {
        return $this->missingBillingIdentity() === [];
    }

    /**
     * The method a document issued for this customer should name: the
     * customer's own choice, or bank transfer for an account that never chose
     * one (and for the "none" sentinel used to switch renewals off).
     */
    public function billingPaymentMethod(): string
    {
        $method = trim((string) $this->default_payment_method);

        return ($method !== '' && strtolower($method) !== 'none')
            ? $method
            : 'banktransfer';
    }

    protected $fillable = [
        'first_name',
        'last_name',
        'company_name',
        'client_type',
        'tax_office',
        'national_id',
        'email',
        'billing_email',
        'address1',
        'address2',
        'city',
        'state',
        'postcode',
        'country',
        'phone_number',
        'phone_prefix',
        'tax_id',
        'status',
        'group_id',
        'currency_id',
        'default_payment_method',
        // The customer's own answer to automatic card payment. Fillable so the
        // client area's toggle can write it through the ordinary update path;
        // no admin form validates a key by this name, so nothing else can.
        'auto_charge',
        'credit',
        'tax_exempt',
        // Read by auto-suspend; set on the admin's client form.
        'override_auto_suspend',
        // The customer's own payment terms; null = the general setting
        // (InvoiceService::defaultDueDate).
        'payment_terms_days',
        'payment_terms_end_of_month',
        'language',
        'notes',
        'affiliate_id',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'status' => ClientStatus::class,
            'credit' => 'decimal:2',
            'tax_exempt' => 'boolean',
            'auto_charge' => 'boolean',
            'late_fee_overide' => 'boolean',
            'override_auto_suspend' => 'boolean',
            'payment_terms_days' => 'integer',
            'payment_terms_end_of_month' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Client $client) {
            if (empty($client->uuid)) {
                $client->uuid = (string) Str::uuid();
            }
        });

        // A verified phone is the number that was verified: a different one
        // has to be proved again, whoever changes it. Writing the same number
        // another way ("0532..." for "532...") is not a change.
        static::updating(function (Client $client) {
            if (! $client->phone_verified_at || $client->isDirty('phone_verified_at')
                || ! $client->isDirty(['phone_number', 'phone_prefix'])) {
                return;
            }

            $was = (clone $client)->forceFill([
                'phone_number' => $client->getOriginal('phone_number'),
                'phone_prefix' => $client->getOriginal('phone_prefix'),
                'country' => $client->getOriginal('country'),
            ]);
            if (WhatsappPhoneVerifier::phoneCandidates($was) !== WhatsappPhoneVerifier::phoneCandidates($client)) {
                $client->phone_verified_at = null;
            }
        });

        // ClientEdit, as WHMCS has it: after the account's own details change.
        // Not for the balance or the login stamp, which move on their own.
        static::updated(function (Client $client) {
            $changes = array_diff_key($client->getChanges(), array_flip(['credit', 'updated_at', 'last_login', 'last_login_at', 'last_login_ip']));
            if ($changes !== []) {
                run_hook('ClientEdit', ['client' => $client, 'userid' => $client->id, 'changes' => $changes, 'olddata' => array_intersect_key($client->getOriginal(), $changes)]);
            }
        });

        // Cascade delete: clean up all child records
        static::deleting(function (Client $client) {
            // ClientDelete, before anything is removed.
            run_hook('ClientDelete', ['client' => $client, 'userid' => $client->id]);

            $client->services()->delete();

            // Invoices and credits stay. Together with the transactions they
            // are the record of what was charged and what was paid, and a
            // client being removed from the list is not a reason for last
            // year's books to change. The client row itself is only soft
            // deleted, so they still point at something.
            $client->tickets()->each(function ($t) {
                $t->replies()->delete();
                $t->notes()->delete();
                $t->delete();
            });
            $client->domains()->delete();
            $client->contacts()->delete();
            $client->orders()->delete();
            Affiliate::where('client_id', $client->id)->delete();
            ClientNote::where('client_id', $client->id)->delete();

            // Delete the login accounts that belong only to this client so
            // they cannot sign back in. An account shared with another client
            // is only detached from this one.
            $client->users()->get()->each(function (User $user) use ($client) {
                if ($user->clients()->where('clients.id', '!=', $client->id)->doesntExist()) {
                    $user->delete();
                }
            });
            $client->users()->detach(); // Remove pivot entries
        });
    }

    /**
     * Services that have not been terminated.
     *
     * Deleting the client takes these rows with it, and nothing closes the
     * accounts on the control panel, so the hosting would carry on running
     * with nothing left to say it exists.
     */
    public function liveServiceCount(): int
    {
        return $this->services()
            ->whereNotIn('status', ['terminated', 'cancelled', 'fraud'])
            ->count();
    }

    /**
     * Domains still registered in this customer's name.
     *
     * The same reason services are counted: deleting the customer takes the
     * domain row with it, and then nothing renews the registration and nothing
     * says it exists, while it carries on at the registrar until it lapses.
     */
    public function liveDomainCount(): int
    {
        return $this->domains()
            ->whereNotIn('status', ['cancelled', 'expired', 'transferred_away', 'fraud'])
            ->count();
    }

    /**
     * A customer with a live service is a live customer.
     *
     * Signing up leaves a client Inactive until something of theirs is
     * actually running, but nothing promoted them when it was: the service
     * read Active while its owner still read Inactive, which then fed the
     * admin lists, the client filters and every "active clients" count.
     *
     * Only Inactive is promoted. Closed is an operator's decision and a new
     * service must not quietly reopen the account.
     *
     * @return bool whether the status changed
     */
    public function activateForLiveService(?string $by = null): bool
    {
        if ($this->status !== ClientStatus::Inactive) {
            return false;
        }

        $this->forceFill(['status' => ClientStatus::Active])->save();

        ActivityLog::log(
            "Client #{$this->id} set active: a service of theirs became active",
            $by,
            $this->id
        );

        return true;
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    public function getDisplayNameAttribute(): string
    {
        return $this->company_name ?: $this->full_name;
    }

    /**
     * The language text kept on the customer's own records is written in:
     * payment and refund descriptions, notes on their invoices. Their own
     * choice, else the shop's default, never the language of whoever was
     * signed in when the record was made.
     */
    public function recordLocale(): string
    {
        return $this->language ?: (string) Setting::get('DefaultLanguage', config('app.locale', 'en'));
    }

    /**
     * The language the customer reads the site in, and so their email: their
     * own if it is switched on, else the shop's default - the rule SetLocale
     * applies to the site. clients.language is "en" by default, also for
     * customers made through the API, so in a shop with English switched off
     * that "en" was often never a choice.
     */
    public function siteLocale(): string
    {
        $default = (string) Setting::get('DefaultLanguage', config('app.locale', 'en'));
        $language = strtolower(trim((string) $this->language));

        if ($language === '') {
            return $default;
        }

        try {
            $active = Language::where('is_active', true)->pluck('code')
                ->map(fn ($code) => strtolower((string) $code))->all();
        } catch (\Throwable) {
            return $language;
        }

        return in_array($language, $active, true) ? $language : $default;
    }

    /**
     * The address invoices and other billing mail goes to.
     *
     * The sign-in address belongs to the account owner and is often a
     * personal mailbox; billing is frequently someone else. When a billing
     * address is set it wins, otherwise the account address is used.
     */
    public function billingEmail(): string
    {
        return $this->billing_email ?: $this->email;
    }

    /** Phone with its international prefix, e.g. "+48 123 456 789". */
    public function getFullPhoneAttribute(): ?string
    {
        if (empty($this->phone_number)) {
            return null;
        }

        $prefix = $this->phone_prefix ?: \App\Support\Countries::phonePrefix($this->country);

        return $prefix ? trim($prefix.' '.$this->phone_number) : $this->phone_number;
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_client')
            ->withPivot('owner', 'permissions')
            ->withTimestamps();
    }

    /** The affiliate that referred this client (set at registration). */
    public function referredBy(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class, 'affiliate_id');
    }

    /** Client group (carries the suspend/terminate exemption flags). */
    public function group(): BelongsTo
    {
        return $this->belongsTo(ClientGroup::class, 'group_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function owner(): ?User
    {
        // The logins are already in hand on a page that listed them, so the
        // owner is read from them rather than asked for again; the client
        // page used to spell this rule out for itself.
        if ($this->relationLoaded('users')) {
            return $this->users->first(fn (User $login) => (bool) ($login->pivot->owner ?? false));
        }

        return $this->users()->wherePivot('owner', true)->first();
    }

    public function scopeActive($query)
    {
        return $query->where('status', ClientStatus::Active);
    }

    /**
     * How the admin lists that pick a client name one: the company with its
     * contact, or the person, and the address that tells two of a name apart.
     */
    public function getSelectLabelAttribute(): string
    {
        $name = $this->company_name ? $this->company_name.' — '.$this->full_name : $this->full_name;

        return $this->email ? "{$name} ({$this->email})" : $name;
    }

    /**
     * The order of those lists: active clients first, then by the label they
     * print (select_label), so a name is where a reader looks for it. Sorting
     * by the company column alone puts everybody without one in a block of
     * their own.
     *
     * Inactive clients stay selectable on purpose: billing an account that
     * is closing is occasionally legitimate, and hiding them would change
     * what the forms can do rather than how they read.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<static>  $query
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    public function scopeForAdminSelect($query)
    {
        return $query
            ->orderByRaw('case when status = ? then 0 else 1 end', [ClientStatus::Active->value])
            ->orderByRaw("coalesce(nullif(company_name, ''), first_name)")
            ->orderBy('first_name')
            ->orderBy('last_name');
    }

    public function scopeSearch($query, string $term)
    {
        $term = trim($term);

        if ($term === '') {
            return $query;
        }

        $like = "%{$term}%";

        return $query->where(function ($q) use ($like) {
            $q->where('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('company_name', 'like', $like)
                ->orWhereHas('services', fn ($service) => $service->where('domain', 'like', $like))
                ->orWhereHas('domains', fn ($domain) => $domain->where('domain', 'like', $like));
        });
    }

    /**
     * Every domain this client is known by: the hosting services and the domain
     * billing records, de-duplicated. The admin search loads both relations in
     * one query so rendering the results does not fan out.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public function knownDomains()
    {
        $this->loadMissing('services', 'domains');

        return $this->services
            ->pluck('domain')
            ->merge($this->domains->pluck('domain'))
            ->filter(fn ($domain) => filled($domain))
            ->unique()
            ->values();
    }
}
