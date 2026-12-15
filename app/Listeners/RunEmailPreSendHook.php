<?php

namespace App\Listeners;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;

/**
 * The EmailPreSend hook, as WHMCS has it: an addon sees every outgoing mail
 * just before it leaves, and can stop it by returning ['abortsend' => true]
 * (a copy kept elsewhere, a recipient on a block list, a mail the customer
 * opted out of). Runs last, on the message as it will be sent.
 *
 * WHMCS tells the hook which mail it is (messagename) and what it is about
 * (relid). Here that is the mailable's class and the record it carries, so an
 * addon can act on one kind of mail, or add the files that belong to one
 * invoice (#628).
 */
class RunEmailPreSendHook
{
    /** The records a mail can be about, in the order the template service reads them. */
    private const RELATED = ['invoice', 'creditNote', 'service', 'order', 'domain', 'ticket', 'client'];

    /** Null to let the mail go, false to cancel it (MessageSending halts on the first non-null). */
    public function handle(MessageSending $event): ?bool
    {
        $mailable = $event->data['__laravel_mailable'] ?? null;
        $class = is_object($mailable) ? $mailable::class : (is_string($mailable) ? $mailable : null);
        [$type, $related] = $this->related($event->data);

        $answers = run_hook('EmailPreSend', [
            'to' => array_keys($event->message->getTo() ?? []),
            'subject' => (string) $event->message->getSubject(),
            'message' => $event->message,
            // Null for a mail sent without a mailable (Mail::raw, a notification).
            'messagename' => $class !== null ? class_basename($class) : null,
            'mailable' => $class,
            'reltype' => $type,
            'relid' => $related?->getKey(),
            'related' => $related,
        ]);

        foreach ($answers as $answer) {
            if (is_array($answer) && ! empty($answer['abortsend'])) {
                Log::info('Outgoing mail stopped by the EmailPreSend hook.', ['subject' => $event->message->getSubject()]);

                return false;
            }
        }

        return null;
    }

    /**
     * What the mail is about: the first record its mailable carries.
     *
     * @return array{0: ?string, 1: ?Model}
     */
    private function related(array $data): array
    {
        foreach (self::RELATED as $property) {
            if (($data[$property] ?? null) instanceof Model) {
                return [$property, $data[$property]];
            }
        }

        return [null, null];
    }
}
