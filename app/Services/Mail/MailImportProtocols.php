<?php

namespace App\Services\Mail;

/**
 * The mail-import protocols a department can be served by. IMAP and POP3 are
 * built in; a module that provides another mailbox transport (the Gmail API,
 * say) registers it from its service provider's boot(), and the protocol
 * appears in the department form and passes validation from then on.
 *
 * Registration is per-process state, rebuilt on every boot, so an uninstalled
 * module's protocols simply stop being offered - and a department still set
 * to one keeps its stored value, which the form shows marked as unavailable.
 */
class MailImportProtocols
{
    /** @var array<string, string> protocol key => display label */
    protected static array $registered = [];

    /** @return array<string, string> the built-ins plus everything registered this boot */
    public static function all(): array
    {
        return array_merge(['imap' => 'IMAP', 'pop3' => 'POP3'], static::$registered);
    }

    /** Register (or relabel) a protocol a module provides. */
    public static function register(string $protocol, string $label): void
    {
        $protocol = strtolower(trim($protocol));

        if ($protocol !== '') {
            static::$registered[$protocol] = $label;
        }
    }

    /**
     * A protocol name the form may show and validation may accept. Matched
     * exactly: consumers compare the stored string with ===, so a value that
     * only differs in case is not the same protocol.
     */
    public static function knows(string $protocol): bool
    {
        return array_key_exists($protocol, static::all());
    }

    /** Test support: forget everything registered. */
    public static function flush(): void
    {
        static::$registered = [];
    }
}
