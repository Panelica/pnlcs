<?php

namespace App\Contracts;

use App\Models\Domain;

/**
 * A registrar module that keeps a DNS zone for a domain registered through
 * it, so a customer with no hosting account can still point the name
 * somewhere. Optional: without it the domain page offers no DNS editor.
 *
 * The zone lives at the registrar. PNLCS stores no records and runs no
 * nameserver; every read and write here is a call to the registrar.
 */
interface ManagesDnsRecords
{
    /**
     * Record types a customer may add, change and delete.
     *
     * @return list<string>
     */
    public function dnsRecordTypes(): array;

    /**
     * The zone's records, or null when the registrar could not be read.
     *
     * `name` is relative to the domain, "@" for the domain itself. `id` is
     * whatever the module needs to find the record again; callers pass it
     * back unchanged. `editable` is false for a record the customer is shown
     * and may not change from here.
     *
     * @return list<array{id: string, type: string, name: string, content: string, ttl: int, priority: ?int, editable: bool}>|null
     */
    public function getDnsRecords(Domain $domain): ?array;

    /** @return array{success: bool, message: string} */
    public function createDnsRecord(Domain $domain, string $type, string $name, string $content, int $ttl, ?int $priority = null): array;

    /** @return array{success: bool, message: string} */
    public function updateDnsRecord(Domain $domain, string $id, string $content, int $ttl, ?int $priority = null): array;

    /** @return array{success: bool, message: string} */
    public function deleteDnsRecord(Domain $domain, string $id): array;

    /**
     * Point the domain at the nameservers that answer for this zone. Records
     * can be prepared before this; they are only served after it. Called on
     * the customer's explicit request and never as a side effect of a save,
     * because it takes the domain away from whoever answers for it now.
     *
     * @return array{success: bool, message: string, nameservers: list<string>}
     */
    public function useRegistrarDns(Domain $domain): array;
}
