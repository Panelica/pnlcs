<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Contact;
use App\Support\ContactForm;
use Illuminate\Http\Request;

/**
 * A client's contacts, from the admin client page.
 *
 * The customer could add, edit and remove their contacts in the client area
 * and staff could not even see them: a customer on the phone asking for their
 * accountant to get the invoices had to be talked through doing it
 * themselves. The rules are the client area's own (ContactForm), so a contact
 * saved here is one the customer can save back unchanged.
 */
class ClientContactController extends Controller
{
    public function store(Request $request, Client $client)
    {
        $validated = $request->validate(ContactForm::rules());

        $contact = Contact::create(ContactForm::emailPreferences($request, creating: true) + $validated + [
            'client_id' => $client->id,
        ]);

        $this->log($client, "Staff added contact {$contact->email} to client #{$client->id}");

        return $this->backToContacts($client)->with('success', __('messages.success.contact_created'));
    }

    public function update(Request $request, Client $client, Contact $contact)
    {
        abort_if($contact->client_id !== $client->id, 404);

        $validated = $request->validate(ContactForm::rules());

        $contact->update($validated + ContactForm::emailPreferences($request));

        $this->log($client, "Staff updated contact {$contact->email} of client #{$client->id}");

        return $this->backToContacts($client)->with('success', __('messages.success.contact_updated'));
    }

    public function destroy(Client $client, Contact $contact)
    {
        abort_if($contact->client_id !== $client->id, 404);

        $contact->delete();

        $this->log($client, "Staff removed contact {$contact->email} from client #{$client->id}");

        return $this->backToContacts($client)->with('success', __('messages.success.contact_removed'));
    }

    /** Contacts receive the client's emails, so who changed them belongs in the client's log. */
    private function log(Client $client, string $description): void
    {
        ActivityLog::log($description, auth('admin')->user()?->full_name ?: 'admin', $client->id);
    }

    private function backToContacts(Client $client)
    {
        return redirect()->route('admin.clients.show', ['client' => $client, 'tab' => 'contacts']);
    }
}
