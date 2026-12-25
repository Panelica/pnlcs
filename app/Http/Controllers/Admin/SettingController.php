<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActivity;
use App\Models\AdminTrustedDevice;
use App\Models\HomepageContent;
use App\Models\HomepageSection;
use App\Models\Language;
use App\Models\Setting;
use App\Services\ThemeManager;
use App\Services\ThemeService;
use App\Support\Timezones;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

class SettingController extends Controller
{
    public function general()
    {
        $settings = Setting::where('group', 'general')->pluck('value', 'setting');
        // The default language is kept by the languages screen, under its own
        // group. Read by group, this form found nothing, selected no option, and
        // the browser posted the first language in the list.
        $settings['DefaultLanguage'] = Setting::get('DefaultLanguage') ?? Language::where('is_default', true)->value('code');

        $invoiceService = app(\App\Services\InvoiceService::class);
        $proformaFormat = trim((string) ($settings['ProformaNumberFormat'] ?? 'PRO-{year}/{month}-{num}'));
        $proformaFormat = $proformaFormat !== '' ? $proformaFormat : 'PRO-{year}/{month}-{num}';

        // The two schemes are separate series. Reading the last row without a
        // type made the VAT box name the latest proforma, and asking for the
        // default type (proforma when the scheme is on) made both previews
        // show the same number.
        $vatLast = \App\Models\Invoice::where('type', 'vat')->where('invoice_num', '!=', '')->orderBy('id', 'desc')->value('invoice_num');
        $proformaLast = \App\Models\Invoice::where('type', 'proforma')->where('invoice_num', '!=', '')->orderBy('id', 'desc')->value('invoice_num');
        $proformaSeq = $invoiceService->nextInvoiceSequence($proformaFormat, 'proforma');

        return view('admin.settings.general', [
            'settings' => $settings,
            'defaultRegistrar' => strtolower(trim((string) Setting::get('default_registrar', ''))),
            'defaultRegistrarChoices' => $this->defaultRegistrarChoices(),
            'mailTransport' => (string) config('mail.default'),
            'balanceRegistrars' => \App\Console\Commands\RegistrarBalanceCheckCommand::watchable(),
            'languages' => Language::active()->orderBy('sort_order')->get(),
            'countries' => \App\Support\Countries::all(),
            'timezoneGroups' => Timezones::grouped(),
            'paymentMethods' => $this->paymentMethods(),
            'invoicePreview' => $invoiceService->generateInvoiceNumber('vat'),
            'invoiceNextSeq' => $invoiceService->nextInvoiceSequence(null, 'vat'),
            'invoiceLast' => $vatLast,
            'proformaEnabled' => ($settings['ProformaEnabled'] ?? '0') === '1',
            'proformaFormat' => $proformaFormat,
            'proformaPreview' => $invoiceService->renderInvoiceNumber($proformaFormat, $proformaSeq),
            'proformaLast' => $proformaLast,
            'invoiceTemplateVocabulary' => \App\Services\InvoicePdfService::customTemplateVocabulary(),
            'invoiceTemplateLanguages' => \App\Services\InvoicePdfService::languageTemplates(),
        ]);
    }

    /**
     * Payment methods the default can be picked from: every usable gateway
     * plus the offline options offered on the invoice form.
     *
     * @return array<int, string>
     */
    protected function paymentMethods(): array
    {
        $gateways = app(\App\Services\Module\ModuleRegistry::class)->usableGateways();

        if (! in_array('banktransfer', $gateways, true)) {
            $gateways[] = 'banktransfer';
        }

        $gateways[] = 'manual';

        return $gateways;
    }

    /**
     * The settings this form owns.
     *
     * Anything else in the request is ignored. It used to be stored, so a
     * stray field became a setting of its own, and a field named after a
     * setting belonging to another screen was overwritten and moved into
     * "general" - Setting::set() writes the group as well as the value, and
     * the screen that owns it looks it up by group.
     */
    private const GENERAL_KEYS = [
        'Address', 'CompanyCity', 'CompanyName',
        'Country', 'DateFormat', 'DefaultLanguage', 'DefaultPaymentMethod', 'Domain', 'CompanyWebsite',
        'DefaultNameserver1', 'DefaultNameserver2', 'DefaultNameserver3', 'DefaultNameserver4', 'DefaultNameserver5',
        'default_registrar',
        'Email', 'EmailFromName', 'MailCopyTo',
        // Files of a staff reply sent with its email, up to this many MB; 0 is off.
        \App\Mail\TicketReplyMail::ATTACHMENT_LIMIT,
        'InvoiceNumberFormat', 'InvoiceNumberYearlyReset', 'InvoiceNumberFirst', 'InvoiceDueDays', 'InvoiceDueEndOfMonth', 'InvoiceDaysBeforeDue', 'BillingRunTime', 'PaymentReminderFirstDays', 'ConsolidatedBillingDay', 'ConsolidatedBillingMonths', 'RenewalNoticeDay', 'InvoiceRenewalsSeparately', 'InvoiceGenerateAsDraft', 'InvoiceLinePeriodDisplay',
        // The invoice document template: the built-in view or an uploaded one.
        // The tax page's two switches (#305).
        'TaxEnabled', 'TaxInclusivePrices', 'TaxRatesAutoUpdate',
        // The legal line printed where no tax is charged (#449, App\Support\TaxNotice).
        'TaxExemptionNotice',
        \App\Support\BillingAddressRequirement::SETTING,
        // Merging two client accounts (#563); off by default.
        \App\Services\ClientMergeService::SETTING,
        'AutoSuspensionDays', 'AutoSuspendInvoicedOnly', 'AutoTerminationDays', 'AutoTerminationEnabled',
        // Warn a customer when a mailbox nears its size limit.
        'MailboxUsageWarningPercent',
        // Tell a customer ahead of time that a service ends without renewing.
        \App\Services\ServiceExpiryNoticeService::SETTING,
        'FraudLabsApiKey', 'FraudLabsEnabled',
        'MaxMindAccountId', 'MaxMindEnabled', 'MaxMindLicenseKey',
        'TwilioAccountSid', 'TwilioAuthToken', 'TwilioVerifyEnabled', 'TwilioVerifyServiceSid',
        'WhatsappVerifyEnabled', 'WhatsappBusinessNumber', 'WhatsappAppSecret', 'WhatsappWebhookVerifyToken',
        'ProformaEnabled', 'ProformaOrdersOnly', 'ProformaNumberFormat', 'ProformaNumberFirst', 'HidePaidProformas', 'ProformaCombinedPaidEmail',
        'LateFeeAmount', 'LateFeeMinDays', 'LateFeeType',
        'CreditNoteOnRefund',
        'MailEnabled', 'MailType', 'MaintenanceMode', 'PhoneNumber',
        'SMTPHost', 'SMTPPassword', 'SMTPPort', 'SMTPSecurity', 'SMTPUsername',
        'PrivacyUrl', 'SystemEmailAddress', 'TaxID', 'Timezone', 'TOSUrl',
        // Saved from the languages screen, which posts to this same endpoint.
        // Its form used to name these settings[OpenAIApiKey] - a shape this
        // handler never reads - so pressing save wrote nothing and said nothing.
        'OpenAIApiKey', 'OpenAIModel',
        'GoogleLoginEnabled', 'GoogleClientId', 'GoogleClientSecret',
        'GithubLoginEnabled', 'GithubClientId', 'GithubClientSecret',
        // Google reCAPTCHA, read through App\Services\RecaptchaService: one
        // switch per guarded form (contact, signed-in ticket form, account
        // opening, sign-in, password reset) and one pair of keys they share.
        // An emailed code before a domain's transfer code or lock (off by default).
        'ConfirmSensitiveActions',
        // The Turkish statutory forms (distance sales, preliminary information,
        // KVKK) for a seller outside Turkey selling to Turkish consumers.
        'TurkishLegalForms',
        // Record storefront domain searches (admin.domains.searches); on by default.
        'DomainSearchLog', 'DomainRenewalReminders',
        'RecaptchaEnabled', 'RecaptchaTicketsEnabled', 'RecaptchaSignupEnabled', 'RecaptchaLoginEnabled', 'RecaptchaPasswordEnabled', 'RecaptchaSiteKey', 'RecaptchaSecretKey',
        // The contact form's minimum fill time (App\Services\FormSpamGuard); 0 is off.
        'FormGuardMinSeconds',
        'EmailVerificationRequired',
        // Refuse sign-ups and the forms that mail somebody from Tor exits, and
        // score an order placed from one (App\Services\TorExitList).
        'TorExitBlock', 'FraudTorExitScore',
        // Seller identity beyond the basics: what a contract, an official
        // invoice and the contact page name. Optional everywhere, required by
        // law in some places.
        'CompanyLegalName', 'TaxOffice', 'MersisNo', 'TradeRegistryNo', 'Postcode', 'State', 'AbuseEmail', 'DpoEmail',
        'AboutText', 'KnowledgeBaseEnabled',
        // Tag Manager, the operator's own code and the consent bar (App\Support\Tracking).
        'TrackingGtmId', 'TrackingConsent', 'TrackingPolicyUrl', 'TrackingHeadCode', 'TrackingFooterCode',
        // What search engines and link previews read (App\Support\Seo).
        'SeoDescription', 'SeoShareImage', 'SeoTwitter', 'RobotsTxt',
        // The shop's social media profiles (App\Support\SocialProfiles).
        'SocialX', 'SocialFacebook', 'SocialInstagram', 'SocialLinkedin', 'SocialYoutube', 'SocialTiktok', 'SocialThreads', 'SocialMedium',
        // Billing in a second currency, with an official rate source.
        'BillingCurrency', 'OfficialRateProvider', 'TcmbRateKind', 'PaymentReferencePrefix', 'PaymentReferenceSource',
        // Official rate sources the operator adds (App\Services\OfficialRateProviders),
        // and the key sent to those that ask for one.
        'OfficialRateProviders', 'OfficialRateApiKey',
        // Orders from these addresses are accepted without payment (testing).
        'AutoApproveOrderEmails',
        // The consumer's online withdrawal from an order (WithdrawalController).
        'OnlineWithdrawal',
        // The registrar float watch.
        'BalanceWatchRegistrar', 'RegistrarBalanceThreshold', 'RegistrarBalanceCurrency', 'RegistrarBalanceAlertEmail',
        // Which endings the domain search suggests next to the one searched,
        // in order, and how many (DomainSearchController).
        'DomainSuggestionTlds', 'DomainSuggestionCount',
        // Names under the shop's own domains a hosting order can take, and the
        // first labels nobody may take (App\Support\FreeSubdomains).
        'FreeSubdomains', 'DisallowedSubdomainPrefixes',
        // How many RDAP lookups one domain sync run makes to fill a missing
        // registration date (0 disables; default 100).
        'DomainSyncRdapMaxPerRun', 'DomainSyncBatchSize', 'DomainSyncDelayMs',
        // Paying renewal invoices with a card the customer has already stored.
        // Off by default; read through App\Support\AutoCharge so the screen
        // and the code cannot disagree about what a blank setting means.
        'AutoChargeEnabled', 'AutoChargeDaysBefore', 'AutoChargeMaxAttempts', 'AutoChargeRetryDays',
    ];

    public function updateGeneral(Request $request)
    {
        // Two forms post here, so every rule is "sometimes": a field a form
        // does not carry is not checked. These values used to be stored as
        // typed - a word in the SMTP port, a negative grace period, a time zone
        // PHP does not know - and failed later, somewhere else.
        $request->validate([
            'Email' => 'sometimes|nullable|email|max:255',
            'SystemEmailAddress' => 'sometimes|nullable|email|max:255',
            'MailCopyTo' => ['sometimes', 'nullable', 'string', 'max:255', new \App\Rules\EmailList],
            // Staff can add a file of 10 MB at most (TicketController).
            \App\Mail\TicketReplyMail::ATTACHMENT_LIMIT => 'sometimes|nullable|integer|between:0,10',
            'AbuseEmail' => 'sometimes|nullable|email|max:255',
            'DpoEmail' => 'sometimes|nullable|email|max:255',
            'Timezone' => 'sometimes|nullable|timezone:all',
            'MailType' => 'sometimes|nullable|in:php_mail,smtp',
            'SMTPPort' => 'sometimes|nullable|integer|between:1,65535',
            'SMTPSecurity' => 'sometimes|nullable|in:tls,ssl,none',
            'FormGuardMinSeconds' => 'sometimes|nullable|integer|between:0,'.\App\Services\FormSpamGuard::MAX_MIN_SECONDS,
            'InvoiceDueDays' => 'sometimes|nullable|integer|min:0',
            'PaymentReminderFirstDays' => 'sometimes|nullable|integer|in:7,3,1,0',
            'DomainRenewalReminders' => 'sometimes|nullable|in:0,1',
            'PaymentReferenceSource' => 'sometimes|nullable|in:id,number',
            'InvoiceDueEndOfMonth' => 'sometimes|nullable|in:0,1',
            'InvoiceNumberFirst' => 'sometimes|nullable|integer|min:0|max:999999999999',
            'ProformaNumberFirst' => 'sometimes|nullable|integer|min:0|max:999999999999',
            // Required when sent: an empty start time must not quietly become
            // the default while the operator believes they set something else.
            'BillingRunTime' => 'sometimes|required|date_format:H:i',
            'InvoiceLinePeriodDisplay' => 'sometimes|nullable|in:cycle,period,cycle_and_period',
            'InvoiceGenerateAsDraft' => 'sometimes|nullable|in:0,1',
            'ConsolidatedBillingDay' => 'sometimes|nullable|integer|between:0,28',
            'ConsolidatedBillingMonths' => 'sometimes|nullable|integer|between:0,3',
            'RenewalNoticeDay' => 'sometimes|nullable|integer|between:0,28',
            'AutoSuspensionDays' => 'sometimes|nullable|integer|min:0',
            'AutoTerminationDays' => 'sometimes|nullable|integer|min:1',
            'MailboxUsageWarningPercent' => 'sometimes|nullable|integer|in:0,70,75,80,85,90,95',
            // Whole days from 1 to 365, separated by commas.
            'ServiceExpiryNoticeDays' => ['sometimes', 'nullable', 'string', 'max:60', 'regex:/^\s*(?:[1-9]\d{0,1}|[12]\d{2}|3[0-5]\d|36[0-5])(?:\s*,\s*(?:[1-9]\d{0,1}|[12]\d{2}|3[0-5]\d|36[0-5]))*\s*$/'],
            'FraudTorExitScore' => 'sometimes|nullable|integer|between:0,100',
            'LateFeeType' => 'sometimes|nullable|in:none,flat,percent',
            'LateFeeAmount' => 'sometimes|nullable|numeric|min:0',
            'LateFeeMinDays' => 'sometimes|nullable|integer|min:0',
            'AutoChargeDaysBefore' => 'sometimes|nullable|integer|min:0',
            'AutoChargeMaxAttempts' => 'sometimes|nullable|integer|min:1',
            'AutoChargeRetryDays' => 'sometimes|nullable|integer|min:'.\App\Support\AutoCharge::MINIMUM_RETRY_DAYS,
            'DomainSuggestionCount' => 'sometimes|nullable|integer|between:1,12',
            'DomainSyncRdapMaxPerRun' => 'sometimes|nullable|integer|min:0|max:10000',
            'DomainSyncBatchSize' => 'sometimes|nullable|integer|min:1|max:1000',
            'DomainSyncDelayMs' => 'sometimes|nullable|integer|min:0|max:10000',
            'default_registrar' => ['sometimes', 'nullable', 'string', \Illuminate\Validation\Rule::in(array_keys($this->defaultRegistrarChoices()))],
            'RegistrarBalanceThreshold' => 'sometimes|nullable|numeric|min:0',
            'TaxExemptionNotice' => 'sometimes|nullable|string|max:500',
            \App\Support\BillingAddressRequirement::SETTING => ['sometimes', 'nullable', \Illuminate\Validation\Rule::in(\App\Support\BillingAddressRequirement::MODES)],
        ]);

        $data = $request->only(self::GENERAL_KEYS);

        $this->checkBillingRunTime($data);

        // An unticked checkbox is absent from the request, not false - so each
        // one is preceded in the form by a hidden field of the same name
        // carrying '0', and the later checkbox overrides it when ticked.
        //
        // This used to be eleven "if it is missing, write '0'" blocks here
        // instead. Two screens post to this endpoint: the general settings form
        // and the AI section of admin/config/languages/index.blade.php, which
        // carries an OpenAI key and a model and nothing else. Saving that one
        // therefore switched off outgoing mail, fraud screening, Google login,
        // email verification, the knowledge base, two-factor verification,
        // proforma invoicing and automatic termination, silently. A form now
        // states its own switches, so a form that does not contain one has no
        // opinion about it.
        //
        // MaintenanceMode gained a hidden field for the opposite reason: it was
        // never in that list, so unticking it said nothing and the stored '1'
        // survived every save. It is read by MaintenanceMode middleware, so the
        // portal could be shut and not reopened.

        // The form never carries the stored mail password back, so an empty
        // field means the operator did not touch it - not that they want the
        // mail account to stop working.
        if (trim((string) ($data['SMTPPassword'] ?? '')) === '') {
            unset($data['SMTPPassword']);
        }

        // Same contract as the mail password: a secret field left blank means
        // "keep what I have", not "delete my key".
        if (trim((string) ($data['OpenAIApiKey'] ?? '')) === '') {
            unset($data['OpenAIApiKey']);
        }
        if (trim((string) ($data['MaxMindLicenseKey'] ?? '')) === '') {
            unset($data['MaxMindLicenseKey']);
        }
        if (trim((string) ($data['FraudLabsApiKey'] ?? '')) === '') {
            unset($data['FraudLabsApiKey']);
        }
        if (trim((string) ($data['TwilioAuthToken'] ?? '')) === '') {
            unset($data['TwilioAuthToken']);
        }
        if (trim((string) ($data['WhatsappAppSecret'] ?? '')) === '') {
            unset($data['WhatsappAppSecret']);
        }
        if (trim((string) ($data['OfficialRateApiKey'] ?? '')) === '') {
            unset($data['OfficialRateApiKey']);
        }

        // The provider list is stored normalised, or not at all: an entry that
        // does not say how to read its answer must not reach an invoice.
        if (array_key_exists('OfficialRateProviders', $data)) {
            $raw = trim((string) $data['OfficialRateProviders']);
            $providers = [];
            if ($raw !== '') {
                [$providers, $errors] = \App\Services\OfficialRateProviders::normalise(json_decode($raw, true));
                if ($errors !== []) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['OfficialRateProviders' => $errors]);
                }
            }
            $data['OfficialRateProviders'] = $providers === [] ? '' : json_encode($providers, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        // The official source is TCMB, NBP, nothing, or a provider in the list.
        if (array_key_exists('OfficialRateProvider', $data) && ! in_array((string) $data['OfficialRateProvider'], ['', 'tcmb', 'nbp'], true)) {
            $listed = array_key_exists('OfficialRateProviders', $data)
                ? array_column((array) json_decode((string) $data['OfficialRateProviders'], true), 'key')
                : array_column(\App\Services\OfficialRateProviders::all(), 'key');
            if (! in_array((string) $data['OfficialRateProvider'], $listed, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['OfficialRateProvider' => __('admin.settings.official_rate_unknown')]);
            }
        }
        if (trim((string) ($data['GoogleClientSecret'] ?? '')) === '') {
            unset($data['GoogleClientSecret']);
        }
        if (trim((string) ($data['GithubClientSecret'] ?? '')) === '') {
            unset($data['GithubClientSecret']);
        }
        if (trim((string) ($data['RecaptchaSecretKey'] ?? '')) === '') {
            unset($data['RecaptchaSecretKey']);
        }

        // The default language is changed the way the languages screen changes
        // it: the language row is marked as well, and the setting keeps its group.
        if (array_key_exists('DefaultLanguage', $data)) {
            $code = (string) $data['DefaultLanguage'];
            unset($data['DefaultLanguage']);
            if ($code !== '' && $code !== Setting::get('DefaultLanguage')) {
                $request->validate(['DefaultLanguage' => [\Illuminate\Validation\Rule::in(Language::eligibleAsDefault()->pluck('code')->all())]]);
                Language::where('is_default', true)->update(['is_default' => false]);
                Language::where('code', $code)->update(['is_default' => true, 'is_active' => true]);
                Setting::set('DefaultLanguage', $code, 'language');
                \App\Translation\TranslationCacheManager::flush();
            }
        }

        // An empty pick means none: the form posts '', which the request turns
        // into null on the way in.
        if (array_key_exists('default_registrar', $data)) {
            $data['default_registrar'] = (string) $data['default_registrar'];
            if ($data['default_registrar'] !== strtolower(trim((string) Setting::get('default_registrar', '')))) {
                \App\Models\ActivityLog::log('Default registrar set to '.($data['default_registrar'] !== '' ? $data['default_registrar'] : 'none'), auth('admin')->user()?->username);
            }
        }

        // No mail type means the mailer configured in .env; choosing that
        // option removes a stored choice rather than storing an empty one.
        if (array_key_exists('MailType', $data) && blank($data['MailType'])) {
            Setting::where('setting', 'MailType')->delete();
            unset($data['MailType']);
        }

        foreach ($data as $key => $value) {
            Setting::set($key, $value, 'general');
        }

        // Switched on with no list yet: fetch it now rather than at the next
        // hourly run, so the switch works from the moment it is saved.
        $torExits = app(\App\Services\TorExitList::class);
        if (\App\Services\TorExitList::needed() && $torExits->stale()) {
            $torExits->refresh();
        }

        return $this->settingsRedirect($request)->with('success', __('messages.success.settings_updated'));
    }

    /** Tabs the general settings page is split into. */
    private const SETTINGS_TABS = ['company', 'invoicing', 'domains', 'notifications', 'security', 'automation', 'seo'];

    /**
     * Back to the settings page on the tab the form was saved from. The
     * browser never sends the address fragment, so the active tab travels in
     * a hidden field. Forms from other screens post here too and carry no
     * field: they go back where they came from, as before. Unknown values
     * land on the page top, and the invoice template helpers name their tab
     * as the fallback.
     */
    protected function settingsRedirect(Request $request, ?string $fallbackTab = null): \Illuminate\Http\RedirectResponse
    {
        $tab = (string) $request->input('settings_tab', '');
        if ($tab === '' && $fallbackTab === null) {
            return back();
        }

        if (! in_array($tab, self::SETTINGS_TABS, true)) {
            $tab = in_array($fallbackTab, self::SETTINGS_TABS, true) ? $fallbackTab : '';
        }

        $url = route('admin.settings.general').($tab !== '' ? '#'.$tab : '');

        return redirect()->to($url);
    }

    /**
     * The registrars a default can be picked from: every registrar that is
     * switched on, manual excluded (manual means "no registrar"). The one
     * already chosen stays in the list while it is switched off: this form
     * saves every tab at once, and a select that could not show the choice
     * would clear it whenever something else is saved.
     *
     * @return array<string, string>
     */
    protected function defaultRegistrarChoices(): array
    {
        $registry = app(\App\Services\Module\ModuleRegistry::class);
        $switchboard = app(\App\Services\Module\ModuleSwitchboard::class);
        $stored = strtolower(trim((string) Setting::get('default_registrar', '')));

        return collect($registry->getRegistrarModules())
            ->push($stored)
            ->unique()
            ->reject(fn ($name) => in_array($name, ['', 'manual'], true))
            ->filter(fn ($name) => $name === $stored || $switchboard->isActive('registrar', $name))
            ->mapWithKeys(function ($name) use ($registry, $switchboard) {
                $label = \App\Models\RegistrarSettings::where('registrar', $name)->get()->pluck('value', 'setting')->get('name');
                $label = $label ?: ($registry->getRegistrarModule($name)?->getModuleName() ?? ucfirst($name));

                return [$name => $switchboard->isActive('registrar', $name) ? $label : $label.' ('.__('common.status.inactive').')'];
            })
            ->all();
    }

    /**
     * Refuse a new billing start time that would suspend or add a late fee
     * without the card charge that is meant to come first: one with midnight
     * between them (BillingSchedule::splitsCharge), and one whose chain would
     * already be partway through. The scheduler picks the change up within a
     * minute and would run only the jobs still ahead.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    private function checkBillingRunTime(array $data): void
    {
        $start = $data['BillingRunTime'] ?? null;
        if ($start === null || $start === \App\Support\BillingSchedule::start()) {
            return;
        }

        $refusal = match (true) {
            \App\Support\BillingSchedule::splitsCharge($start) => 'billing_run_time_midnight',
            \App\Support\BillingSchedule::isUnderWay($start, now()) => 'billing_run_time_under_way',
            default => null,
        };

        if ($refusal !== null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['BillingRunTime' => __('admin.settings.'.$refusal)]);
        }
    }

    public function testEmail(Request $request)
    {
        $settings = Setting::where('group', 'general')->pluck('value', 'setting')->toArray();

        $toAddress = $settings['SystemEmailAddress'] ?? null;
        if (empty($toAddress)) {
            $toAddress = $settings['Email'] ?? null;
        }
        if (empty($toAddress)) {
            return response()->json([
                'success' => false,
                'message' => __('messages.error.no_recipient_address_configured'),
            ]);
        }

        // The same resolver the application boots with. This used to be a
        // second copy that handled PHP mail when the real one did not, so the
        // button could succeed down a road no real email ever travelled.
        $transport = \App\Support\MailTransport::configure();

        $fromAddress = $settings['SystemEmailAddress'] ?? 'noreply@example.com';
        $fromName = $settings['EmailFromName'] ?? 'PNLCS';

        try {
            $sent = Mail::raw(__('messages.email.test_body'), function ($message) use ($toAddress, $fromAddress, $fromName) {
                $message->to($toAddress)
                         ->subject(__('messages.email.test_subject'))
                         ->from($fromAddress, $fromName);
            });

            // A MessageSending listener may cancel the send (mail switched off
            // on this page, a mail hook); the mailer then returns null. The
            // button used to report it as sent.
            if ($sent === null) {
                return response()->json([
                    'success' => false,
                    'message' => \App\Listeners\SuppressMailWhenDisabled::isOn($settings['MailEnabled'] ?? null)
                        ? __('admin.settings.test_email_cancelled')
                        : __('admin.settings.test_email_mail_off'),
                ]);
            }

            return response()->json([
                'success' => true,
                // Which road it went down. "log" means it went into a file and
                // nobody received it, which is worth saying out loud.
                'transport' => $transport,
                'message' => __('messages.email.test_sent', ['address' => $toAddress])
                    .' ('.__('admin.settings.sending_via', ['transport' => $transport]).')',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function myAccount(Request $request)
    {
        $admin = auth("admin")->user();
        $languages = Language::active()->orderBy('sort_order')->get();
        $trustedDevices = $admin->trustedDevices()
            ->where("expires_at", ">", now())
            ->orderByDesc("last_used_at")
            ->get();
        $currentDevice = AdminTrustedDevice::findValid(
            $admin,
            $request->cookie(AdminTrustedDevice::COOKIE_NAME)
        );
        $activities = AdminActivity::where("admin_id", $admin->id)
            ->where("created_at", ">=", now()->subDays(AdminActivity::RETENTION_DAYS))
            ->orderByDesc("created_at")
            ->orderByDesc("id")
            ->paginate(10, ["*"], "activity_page")
            ->withQueryString();

        return view("admin.settings.my-account", compact("admin", "languages", "trustedDevices", "currentDevice", "activities"));
    }

    public function updateMyAccount(Request $request)
    {
        $admin = auth("admin")->user();

        $request->validate([
            "first_name"   => "required|string|max:100",
            "last_name"    => "required|string|max:100",
            "email"        => "required|email|unique:admins,email," . $admin->id,
            "signature"    => "nullable|string|max:1000",
            'language' => 'required|string|exists:languages,code',
            'ticket_reply_order' => 'nullable|in:oldest,newest',
            "new_password" => "nullable|min:8|confirmed",
        ]);

        if (! Language::where('code', $request->language)->where('is_active', true)->exists()) {
            return back()->withErrors(['language' => __('admin.settings.language_unavailable')])->withInput();
        }

        $data = $request->only(["first_name", "last_name", "email", "signature", "language"]);

        $passwordChanged = $request->filled("new_password");
        if ($passwordChanged) {
            $data["password"] = bcrypt($request->new_password);
        }

        // Interface preferences: only what the form sent is written, so a
        // choice it did not carry keeps its value.
        if ($request->filled('ticket_reply_order')) {
            $data['preferences'] = array_merge((array) $admin->preferences, $request->only('ticket_reply_order'));
        }

        $admin->update($data);

        // Admin::updated() removes the remembered browsers. The browser
        // making this change must lose its own cookie too.
        if ($passwordChanged) {
            Cookie::expire(AdminTrustedDevice::COOKIE_NAME, '/');
        }

        AdminActivity::record(
            $admin,
            $passwordChanged ? AdminActivity::PASSWORD_CHANGED : AdminActivity::PROFILE_UPDATED
        );

        $request->session()->put('locale', $data['language']);
        cookie()->queue('pnlcs_locale', $data['language'], 43200);

        return back()->with("success", __("admin.messages.account_updated"));
    }

    public function destroyTrustedDevice(Request $request, AdminTrustedDevice $device)
    {
        abort_unless((int) $device->admin_id === (int) auth('admin')->id(), 404);

        $cookie = $request->cookie(AdminTrustedDevice::COOKIE_NAME);
        $isCurrent = $cookie && hash_equals($device->token_hash, hash('sha256', $cookie));

        $admin = auth('admin')->user();
        AdminActivity::record($admin, AdminActivity::TRUSTED_DEVICE_REMOVED);
        $device->delete();

        if ($isCurrent) {
            Cookie::expire(AdminTrustedDevice::COOKIE_NAME, '/');
        }

        return back()->with("success", __("admin.settings.trusted_device_removed"));
    }

    // ═══════════════════════════════════════════════════════
    // APPEARANCE / THEME
    // ═══════════════════════════════════════════════════════

    public function appearance(ThemeManager $themeManager)
    {
        $presets     = ThemeService::getPresets();
        $theme       = ThemeService::getActiveTheme();
        $logoPath    = Setting::get('custom_logo_path', '');
        $faviconPath = Setting::get('custom_favicon_path', '');

        // Homepage sections for builder tab
        $sections = HomepageSection::orderBy('sort_order')->get();

        // White-label settings
        $whitelabel = [
            'company_name'  => Setting::get('whitelabel_company_name', ''),
            'company_url'   => Setting::get('whitelabel_company_url', ''),
            'support_email' => Setting::get('whitelabel_support_email', ''),
            'copyright'     => Setting::get('whitelabel_copyright', ''),
            'remove_branding' => Setting::get('whitelabel_remove_branding', '0'),
        ];

        // Dark mode
        $darkModeEnabled = Setting::get('dark_mode_enabled', '0');

        // Installed themes (WordPress-style)
        $installedThemes = $themeManager->getInstalled();

        return view('admin.settings.appearance', [
            'presets'           => $presets,
            'activePreset'      => $theme['preset'],
            'activeColors'      => $theme['colors'],
            'logoPath'          => $logoPath,
            'faviconPath'       => $faviconPath,
            'sections'          => $sections,
            'whitelabel'        => $whitelabel,
            'darkModeEnabled'   => $darkModeEnabled,
            'tokenGroups'       => ThemeService::getTokenGroups(),
            'tokenLabels'       => ThemeService::getTokenLabels(),
            'colorKeys'         => ThemeService::getColorKeys(),
            'installedThemes'   => $installedThemes,
        ]);
    }

    public function updateAppearance(Request $request)
    {
        $presetNames = array_keys(ThemeService::getPresets());
        $presetNames[] = 'custom';

        $request->validate([
            'preset' => 'required|string|in:' . implode(',', $presetNames),
        ]);

        $preset = $request->input('preset');
        $presets = ThemeService::getPresets();

        if ($preset === 'custom') {
            $allKeys = [];
            foreach (ThemeService::getTokenGroups() as $keys) {
                $allKeys = array_merge($allKeys, $keys);
            }
            $colorKeys = ThemeService::getColorKeys();
            $colors = [];
            $invalid = [];
            foreach ($allKeys as $key) {
                $val = $request->input("colors.{$key}");
                if ($val) {
                    $val = trim((string) $val);
                    // Each token becomes one CSS value; anything else is refused
                    // rather than saved and printed on every page.
                    if (! ThemeService::isValidTokenValue($key, $val)) {
                        $invalid["colors.{$key}"] = __('admin.appearance.invalid_token', ['token' => ThemeService::getTokenLabels()[$key] ?? $key]);

                        continue;
                    }
                    $colors[$key] = in_array($key, $colorKeys) && preg_match('/^#[0-9a-fA-F]{6}$/', $val) ? strtolower($val) : $val;
                } else {
                    $colors[$key] = $presets['starter']['colors'][$key] ?? '';
                }
            }
            if ($invalid) {
                return back()->withErrors($invalid)->withInput();
            }
            Setting::set('active_theme_preset', 'custom', 'appearance');
            Setting::set('active_theme', json_encode($colors), 'appearance');
        } else {
            $colors = $presets[$preset]['colors'];
            Setting::set('active_theme_preset', $preset, 'appearance');
            Setting::set('active_theme', json_encode($colors), 'appearance');
        }

        ThemeService::clearCache();

        return back()->with('success', __('messages.success.appearance_updated_successfully'));
    }

    // ═══════════════════════════════════════════════════════
    // THEME CRUD (WordPress-style)
    // ═══════════════════════════════════════════════════════

    public function activateTheme(Request $request, ThemeManager $themeManager)
    {
        $request->validate(['slug' => 'required|string|max:50']);
        $slug = $request->input('slug');

        if ($themeManager->activate($slug)) {
            return back()->with('success', __('admin.messages.theme_activated', ['name' => $slug]));
        }

        return back()->with('error', __('messages.error.theme_not_found_or_invalid'));
    }

    /**
     * Install a theme from a zip.
     *
     * A theme is Blade: its views are prepended to the view path and compiled,
     * so whatever is in them runs as the web user. Uploading one is therefore
     * the same privilege as deploying code - not what "manage settings" reads
     * like in the permission list, which is how a settings role could reach it
     * (reported privately in October 2026). Only a full administrator may
     * bring theme files in; the rest of the appearance screen is unchanged.
     */
    public function installTheme(Request $request, ThemeManager $themeManager)
    {
        if (! auth('admin')->user()?->role?->is_full_admin) {
            abort(403, 'Installing a theme requires a full administrator account.');
        }

        $request->validate([
            'theme_zip' => 'required|file|mimes:zip|max:20480',
        ]);

        $result = $themeManager->install($request->file('theme_zip'));

        if ($result['success']) {
            return back()->with('success', __('admin.messages.theme_installed', ['name' => $result['name']]));
        }

        return back()->with('error', $result['message']);
    }

    public function deleteTheme(string $slug, ThemeManager $themeManager)
    {
        $result = $themeManager->delete($slug);

        if ($result['success']) {
            return back()->with('success', __('messages.success.theme_deleted'));
        }

        return back()->with('error', $result['message']);
    }


    public function downloadTheme(string $slug, ThemeManager $themeManager)
    {
        $themes = $themeManager->getInstalled();
        if (!isset($themes[$slug])) {
            return back()->with('error', __('messages.error.theme_not_found'));
        }

        $themePath = base_path('themes/' . $slug);
        $zipName = $slug . '-v' . ($themes[$slug]->version ?? '1.0.0') . '.zip';
        $tmpZip = storage_path('app/tmp/' . $zipName);

        if (!is_dir(dirname($tmpZip))) {
            mkdir(dirname($tmpZip), 0755, true);
        }

        $zip = new \ZipArchive();
        if ($zip->open($tmpZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return back()->with('error', __('messages.error.could_not_create_zip_archive'));
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($themePath, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($files as $file) {
            if (!$file->isDir()) {
                $filePath = $file->getRealPath();
                $relativePath = $slug . '/' . substr($filePath, strlen($themePath) + 1);
                $zip->addFile($filePath, $relativePath);
            }
        }

        $zip->close();

        return response()->download($tmpZip, $zipName)->deleteFileAfterSend(true);
    }
    // ═══════════════════════════════════════════════════════
    // LOGO & FAVICON
    // ═══════════════════════════════════════════════════════

    public function uploadLogo(Request $request)
    {
        $request->validate([
            'logo' => 'required|image|mimes:png,jpg,jpeg,webp|max:2048',
        ]);

        $file = $request->file('logo');
        // The extension comes from the content the rule checked, not from the
        // name the browser sent: logo.html holding a PNG is still a PNG.
        $filename = 'logo_' . time() . '.' . $file->guessExtension();
        $file->move(public_path('branding'), $filename);

        Setting::set('custom_logo_path', '/branding/' . $filename, 'appearance');
        ThemeService::clearCache();

        return back()->with('success', __('messages.success.logo_uploaded'));
    }

    public function uploadFavicon(Request $request)
    {
        $request->validate([
            // Not 'image': Laravel's image rule has no ICO, so every .ico was refused.
            // No SVG either: the file is served from public/branding on the
            // panel's own origin, where a script inside an SVG would run.
            'favicon' => 'required|file|mimes:png,ico|max:512',
        ]);

        $file = $request->file('favicon');
        $filename = 'favicon_' . time() . '.' . $file->guessExtension();
        $file->move(public_path('branding'), $filename);

        Setting::set('custom_favicon_path', '/branding/' . $filename, 'appearance');
        ThemeService::clearCache();

        return back()->with('success', __('messages.success.favicon_uploaded'));
    }

    public function removeLogo()
    {
        $path = $this->brandingFile((string) Setting::get('custom_logo_path', ''));
        if ($path !== null) {
            File::delete($path);
        }
        Setting::set('custom_logo_path', '', 'appearance');
        ThemeService::clearCache();

        return back()->with('success', __('messages.success.logo_removed'));
    }

    private function brandingFile(string $path): ?string
    {
        if (! str_starts_with($path, '/branding/')) {
            return null;
        }
        $name = substr($path, strlen('/branding/'));
        if ($name === '' || basename($name) !== $name) {
            return null;
        }
        $dir = realpath(public_path('branding'));
        $candidate = $dir !== false ? $dir.'/'.$name : null;
        if ($candidate === null || ! is_file($candidate) || is_link($candidate)) {
            return null;
        }
        $real = realpath($candidate);

        return $real !== false && dirname($real) === $dir ? $real : null;
    }

    // ═══════════════════════════════════════════════════════
    // HOMEPAGE BUILDER
    // ═══════════════════════════════════════════════════════

    public function removeFavicon()
    {
        $path = $this->brandingFile((string) Setting::get("custom_favicon_path", ""));
        if ($path !== null) {
            File::delete($path);
        }
        Setting::set("custom_favicon_path", "", "appearance");
        ThemeService::clearCache();

        return back()->with("success", __("admin.messages.favicon_removed"));
    }

    // ═══════════════════════════════════════════════════════
    // INVOICE TEMPLATE
    // ═══════════════════════════════════════════════════════

    /**
     * Store an uploaded language invoice template (a plain HTML document with
     * {placeholders}) on the private disk. Language and version are read from
     * the file name "<LANG>_invoice_template_v<VER>.html"; any other name is
     * rejected. Only HTML/text is accepted: the template is data, never code.
     */
    public function uploadInvoiceTemplate(Request $request)
    {
        $request->validate([
            'template' => 'required|file|max:2048|mimes:html,htm,txt',
        ]);

        $file = $request->file('template');
        $name = basename((string) $file->getClientOriginalName());
        $parsed = \App\Services\InvoicePdfService::parseTemplateFilename($name);

        if ($parsed === null) {
            return $this->settingsRedirect($request, 'invoicing')
                ->with('error', __('admin.settings.invoice_template_name_invalid'));
        }

        $dir = dirname(\App\Services\InvoicePdfService::customTemplatePath());
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $filename = $parsed['language'].'_invoice_template_v'.$parsed['version'].'.html';
        file_put_contents($dir.'/'.$filename, (string) file_get_contents($file->getRealPath()));

        return $this->settingsRedirect($request, 'invoicing')
            ->with('success', __('admin.settings.invoice_template_uploaded'));
    }

    public function removeInvoiceTemplate(Request $request)
    {
        $file = basename((string) $request->input('file'));

        // Only a language template may be removed by name; never a path.
        $parsed = \App\Services\InvoicePdfService::parseTemplateFilename($file);
        if ($parsed === null) {
            abort(400);
        }

        $dir = realpath(dirname(\App\Services\InvoicePdfService::customTemplatePath()));
        $path = $dir !== false ? $dir.'/'.$file : null;
        if ($path !== null && is_file($path) && ! is_link($path) && realpath($path) !== false && dirname((string) realpath($path)) === $dir) {
            File::delete($path);
        }

        return $this->settingsRedirect($request, 'invoicing')
            ->with('success', __('admin.settings.invoice_template_removed'));
    }

    public function downloadInvoiceTemplate(Request $request)
    {
        $file = basename((string) $request->input('file'));

        $parsed = \App\Services\InvoicePdfService::parseTemplateFilename($file);
        if ($parsed === null) {
            abort(404);
        }

        $path = dirname(\App\Services\InvoicePdfService::customTemplatePath()).'/'.$file;
        if (! is_file($path)) {
            abort(404);
        }

        return response()->download($path);
    }

    public function sectionsList()
    {
        $sections = HomepageSection::orderBy('sort_order')->get();
        return response()->json(['sections' => $sections]);
    }

    public function sectionsReorder(Request $request)
    {
        $request->validate([
            'order' => 'required|array',
            'order.*' => 'integer|exists:homepage_sections,id',
        ]);

        foreach ($request->input('order') as $index => $id) {
            HomepageSection::where('id', $id)->update(['sort_order' => $index + 1]);
        }

        return response()->json(['success' => true]);
    }

    public function sectionUpdate(Request $request, HomepageSection $section)
    {
        $request->validate([
            'is_enabled' => 'sometimes|boolean',
            'config' => 'sometimes|nullable|array',
        ]);

        if ($request->has('is_enabled')) {
            $section->is_enabled = (bool) $request->input('is_enabled');
        }
        if ($request->has('config')) {
            $section->config = $request->input('config');
        }

        $section->save();

        return response()->json(['success' => true, 'section' => $section]);
    }

    public function sectionContent(string $slug)
    {
        $section = HomepageSection::where('slug', $slug)->firstOrFail();
        $content = HomepageContent::where('section_slug', $slug)->get();

        return response()->json([
            'section' => $section,
            'content' => $content,
        ]);
    }

    public function sectionContentSave(Request $request, string $slug)
    {
        $section = HomepageSection::where('slug', $slug)->firstOrFail();

        $request->validate([
            'content' => 'required|array',
            'content.*.key' => 'required|string',
            'content.*.value' => 'nullable|string',
            'content.*.type' => 'sometimes|string|in:text,html,json',
        ]);

        foreach ($request->input('content') as $item) {
            HomepageContent::updateOrCreate(
                [
                    'section_slug' => $slug,
                    'content_key' => $item['key'],
                ],
                [
                    'content_value' => $item['value'] ?? '',
                    'content_type' => $item['type'] ?? 'text',
                ]
            );
        }

        return response()->json(['success' => true]);
    }

    // ═══════════════════════════════════════════════════════
    // WHITE-LABEL
    // ═══════════════════════════════════════════════════════

    public function whitelabelSave(Request $request)
    {
        $request->validate([
            'company_name'  => 'nullable|string|max:100',
            'company_url'   => 'nullable|url|max:255',
            'support_email' => 'nullable|email|max:255',
            'copyright'     => 'nullable|string|max:200',
            'remove_branding' => 'sometimes|boolean',
        ]);

        // Only what was submitted. Reading every field with a default of '' meant
        // a form carrying one input silently blanked the other four, so the
        // company name could not be offered anywhere except inside this one
        // form - and it is the field people look for first.
        $fields = [
            'company_name'    => 'whitelabel_company_name',
            'company_url'     => 'whitelabel_company_url',
            'support_email'   => 'whitelabel_support_email',
            'copyright'       => 'whitelabel_copyright',
        ];

        foreach ($fields as $input => $setting) {
            if ($request->has($input)) {
                Setting::set($setting, (string) $request->input($input, ''), 'whitelabel');
            }
        }

        // An unticked checkbox sends nothing, so this one is decided by whether
        // its own form was the one submitted rather than by presence.
        if ($request->has('whitelabel_full_form')) {
            Setting::set('whitelabel_remove_branding', $request->input('remove_branding', '0'), 'whitelabel');
        }

        ThemeService::clearCache();

        // Back to the tab the form lives on, not to whichever one the page opens
        // with: saving and being returned to a different screen reads as nothing
        // having happened.
        return back()->with('success', __('messages.success.whitelabel_saved'))
            ->with('appearance_tab', $request->input('return_tab', 'whitelabel'));
    }

    // ═══════════════════════════════════════════════════════
    // DARK MODE
    // ═══════════════════════════════════════════════════════

    public function darkModeSave(Request $request)
    {
        $request->validate([
            'dark_mode_enabled' => 'sometimes|boolean',
        ]);

        Setting::set('dark_mode_enabled', $request->input('dark_mode_enabled', '0'), 'appearance');
        ThemeService::clearCache();

        return back()->with('success', __('messages.success.darkmode_saved'));
    }
}
