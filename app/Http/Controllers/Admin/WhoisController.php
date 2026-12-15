<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\DomainAvailability;
use App\Services\RdapAvailability;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class WhoisController extends Controller
{
    public function index()
    {
        return view("admin.whois", ["result" => null, "domain" => null, "server" => null]);
    }

    public function lookup(Request $request)
    {
        $request->validate(["domain" => "required|string|max:253"]);

        $domain = trim(strtolower($request->domain));
        // Strip http/https/www
        $domain = preg_replace("#^https?://(www\\.)?#", "", $domain);
        $domain = rtrim($domain, "/");

        $parts = explode(".", $domain);
        if (count($parts) < 2) {
            return back()->withErrors(["domain" => __("messages.whois.invalid_domain")]);
        }

        // The same servers the availability search asks (IANA's list, kept
        // in one place), by the name's whole suffix or its last label.
        $whoisServer = DomainAvailability::whoisServerFor($domain);

        if (!$whoisServer) {
            // A registry without port-43 WHOIS (.dev, .app, .info...) answers
            // over RDAP.
            $rdap = $this->doRdapLookup($domain);
            if ($rdap !== null) {
                return view("admin.whois", ["result" => $rdap, "domain" => $domain, "server" => $rdap["server"]]);
            }

            $result = [
                "raw"      => __("messages.whois.no_server_known", ["tld" => $parts[count($parts) - 1]]),
                "domain"   => $domain,
                "server"   => "unknown",
                "parsed"   => [],
                "error"    => true,
            ];
            return view("admin.whois", ["result" => $result, "domain" => $domain, "server" => "unknown"]);
        }

        $raw    = $this->doWhoisLookup($domain, $whoisServer);
        $parsed = $this->parseWhois($raw);

        $result = [
            "raw"    => $raw ?: "(No response received)",
            "domain" => $domain,
            "server" => $whoisServer,
            "parsed" => $parsed,
            "error"  => false,
        ];

        return view("admin.whois", ["result" => $result, "domain" => $domain, "server" => $whoisServer]);
    }

    protected function doWhoisLookup(string $domain, string $server): string
    {
        $conn = @fsockopen($server, 43, $errno, $errstr, 8);
        if (!$conn) {
            return __("messages.whois.connect_error", ["server" => $server, "errno" => $errno, "errstr" => $errstr]);
        }

        fwrite($conn, $domain . "\r\n");
        $response = "";
        $deadline = microtime(true) + 8;
        while (!feof($conn) && microtime(true) < $deadline) {
            $chunk = fread($conn, 4096);
            if ($chunk === false) break;
            $response .= $chunk;
        }
        fclose($conn);

        return $response;
    }

    /**
     * The registry's RDAP record for a name, in the shape lookup() shows, or
     * null when no RDAP server is known for it or it did not answer.
     */
    protected function doRdapLookup(string $domain): ?array
    {
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $domain)) {
            return null;
        }

        $base = app(RdapAvailability::class)->serverFor($domain);
        if ($base === null) {
            return null;
        }

        try {
            $response = Http::timeout(8)->connectTimeout(3)
                ->withHeaders(["Accept" => "application/rdap+json", "User-Agent" => "PNLCS"])
                ->get($base . "domain/" . $domain);
        } catch (\Throwable) {
            return null;
        }

        $record = $response->json();
        if (!is_array($record)) {
            return null;
        }

        return [
            "raw"    => json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            "domain" => $domain,
            "server" => (string) parse_url($base, PHP_URL_HOST),
            "parsed" => $response->successful() ? $this->parseRdap($record) : [],
            "error"  => false,
        ];
    }

    /** The fields parseWhois() reads from a WHOIS answer, from an RDAP domain object (RFC 9083). */
    protected function parseRdap(array $record): array
    {
        $parsed = [];

        foreach ((array) ($record["entities"] ?? []) as $entity) {
            if (!in_array("registrar", (array) ($entity["roles"] ?? []), true)) {
                continue;
            }
            foreach ((array) ($entity["vcardArray"][1] ?? []) as $property) {
                if (($property[0] ?? null) === "fn" && is_string($property[3] ?? null)) {
                    $parsed["Registrar"] = $property[3];
                }
            }
            foreach ((array) ($entity["publicIds"] ?? []) as $id) {
                if (($id["type"] ?? null) === "IANA Registrar ID" && is_scalar($id["identifier"] ?? null)) {
                    $parsed["Registrar IANA ID"] = (string) $id["identifier"];
                }
            }
        }

        $events = ["registration" => "Creation Date", "expiration" => "Expiry Date", "last changed" => "Updated Date"];
        foreach ((array) ($record["events"] ?? []) as $event) {
            $label = $events[$event["eventAction"] ?? ""] ?? null;
            if ($label !== null && is_string($event["eventDate"] ?? null)) {
                $parsed[$label] = $event["eventDate"];
            }
        }

        $nameServers = array_values(array_filter(array_map(
            fn ($ns) => is_string($ns["ldhName"] ?? null) ? strtolower($ns["ldhName"]) : null,
            (array) ($record["nameservers"] ?? [])
        )));
        if ($nameServers !== []) {
            $parsed["Name Servers"] = count($nameServers) === 1 ? $nameServers[0] : $nameServers;
        }

        $status = array_values(array_filter((array) ($record["status"] ?? []), "is_string"));
        if ($status !== []) {
            $parsed["Status"] = count($status) === 1 ? $status[0] : $status;
        }

        if (isset($record["secureDNS"]["delegationSigned"])) {
            $parsed["DNSSEC"] = $record["secureDNS"]["delegationSigned"] ? "signedDelegation" : "unsigned";
        }

        return $parsed;
    }

    protected function parseWhois(string $raw): array
    {
        $fields = [
            "Registrar"         => ["Registrar:", "Registrar Name:"],
            "Registrar URL"     => ["Registrar URL:"],
            "Registrant Name"   => ["Registrant Name:", "Registrant Organization:"],
            "Creation Date"     => ["Creation Date:", "Created:", "Registration Date:", "Domain Registration Date:"],
            "Expiry Date"       => ["Registry Expiry Date:", "Expiration Date:", "Paid-till:", "Expiry Date:", "Domain Expiration Date:"],
            "Updated Date"      => ["Updated Date:", "Last Updated:", "Last update:"],
            "Name Servers"      => ["Name Server:", "Nserver:"],
            "Status"            => ["Domain Status:", "Status:"],
            "DNSSEC"            => ["DNSSEC:"],
            "Registrar IANA ID" => ["Registrar IANA ID:"],
        ];

        $parsed = [];
        foreach ($fields as $label => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match_all("/^" . preg_quote($pattern, "/") . "\s*(.+)$/mi", $raw, $matches)) {
                    $values = array_map("trim", $matches[1]);
                    $parsed[$label] = count($values) === 1 ? $values[0] : $values;
                    break;
                }
            }
        }

        return $parsed;
    }
}
