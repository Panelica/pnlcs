<?php

namespace Modules\Addons\BankPayments\Services\Statements;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;
use Modules\Addons\BankPayments\Support\TransferTitle;

/**
 * ISO 20022 camt.053.001.08 BankToCustomerStatement parser.
 *
 * The XML is validated against the bundled official schema before any data is
 * read. Only booked credits become bank transactions; debit and reversed
 * entries are deliberately skipped.
 */
class Camt053Parser implements BankStatementParser
{
    public const ISO_NAMESPACE = 'urn:iso:std:iso:20022:tech:xsd:camt.053.001.08';

    public function parse(string $contents, string $filename): array
    {
        $document = new DOMDocument;
        $document->resolveExternals = false;
        $document->substituteEntities = false;

        if (! @$document->loadXML($contents, LIBXML_NONET | LIBXML_NOBLANKS)) {
            throw new InvalidArgumentException(__('bank-payments::dashboard.import_invalid_camt'));
        }

        $schema = dirname(__DIR__, 2).'/resources/iso20022/camt.053.001.08.xsd';

        if (! is_file($schema) || ! @$document->schemaValidate($schema)) {
            throw new InvalidArgumentException(__('bank-payments::dashboard.import_invalid_camt'));
        }

        $xpath = new DOMXPath($document);
        $transactions = [];

        foreach ($this->nodes($xpath, '//*[local-name()="Stmt"]') as $statement) {
            $statementRef = $this->text($xpath, $statement, './*[local-name()="Id"]');
            $recipientAccount = $this->account($this->text($xpath, $statement,
                './*[local-name()="Acct"]/*[local-name()="Id"]/*[local-name()="IBAN"]'
            ) ?: $this->text($xpath, $statement,
                './*[local-name()="Acct"]/*[local-name()="Id"]/*[local-name()="Othr"]/*[local-name()="Id"]'
            ));
            $statementCurrency = $this->text($xpath, $statement, './*[local-name()="Acct"]/*[local-name()="Ccy"]');

            foreach ($this->nodes($xpath, './*[local-name()="Ntry"]', $statement) as $entry) {
                $transaction = $this->entry($xpath, $entry, $statementRef, $recipientAccount, $statementCurrency, $filename);

                if ($transaction !== null) {
                    $transactions[] = $transaction;
                }
            }
        }

        return $transactions;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function entry(DOMXPath $xpath, DOMElement $entry, ?string $statementRef, ?string $recipientAccount, ?string $statementCurrency, string $filename): ?array
    {
        $indicator = strtoupper($this->text($xpath, $entry, './*[local-name()="CdtDbtInd"]'));

        if ($indicator !== 'CRDT') {
            return null;
        }

        if (strtolower($this->text($xpath, $entry, './*[local-name()="RvslInd"]')) === 'true') {
            return null;
        }

        $status = strtoupper($this->text($xpath, $entry,
            './*[local-name()="Sts"]/*[local-name()="Cd"]'
        ) ?: $this->text($xpath, $entry, './*[local-name()="Sts"]'));

        if ($status !== '' && $status !== 'BOOK') {
            return null;
        }

        $amountNode = $this->node($xpath, './*[local-name()="Amt"]', $entry);
        if (! $amountNode instanceof DOMElement) {
            return null;
        }

        $amount = round((float) $this->text($xpath, $amountNode, '.'), 2);
        $currency = strtoupper($amountNode->getAttribute('Ccy') ?: (string) $statementCurrency);
        $date = $this->date($this->text($xpath, $entry, './*[local-name()="BookgDt"]/*[local-name()="Dt"]')
            ?: $this->text($xpath, $entry, './*[local-name()="ValDt"]/*[local-name()="Dt"]'));

        if ($amount <= 0 || $currency === '' || $date === null) {
            return null;
        }

        $detail = $this->node($xpath, './*[local-name()="NtryDtls"]/*[local-name()="TxDtls"]', $entry);
        $reference = '';
        $sender = null;
        $senderAccount = null;
        $endToEnd = null;
        $addtl = $this->text($xpath, $entry, './*[local-name()="AddtlNtryInf"]');

        if ($detail instanceof DOMElement) {
            $ustrd = $this->texts($xpath, './*[local-name()="RmtInf"]/*[local-name()="Ustrd"]', $detail);
            $structured = $this->text($xpath, $detail,
                './*[local-name()="RmtInf"]/*[local-name()="Strd"]/*[local-name()="CdtrRefInf"]/*[local-name()="Ref"]'
            );
            $endToEnd = $this->text($xpath, $detail, './*[local-name()="Refs"]/*[local-name()="EndToEndId"]');
            $reference = trim(implode(' ', array_filter([$structured, implode(' ', $ustrd), $endToEnd, $addtl])));
            $sender = $this->text($xpath, $detail,
                './*[local-name()="RltdPties"]/*[local-name()="Dbtr"]/*[local-name()="Pty"]/*[local-name()="Nm"]'
            ) ?: $this->text($xpath, $detail,
                './*[local-name()="RltdPties"]/*[local-name()="Dbtr"]/*[local-name()="Nm"]'
            );
            $senderAccount = $this->text($xpath, $detail,
                './*[local-name()="RltdPties"]/*[local-name()="DbtrAcct"]/*[local-name()="Id"]/*[local-name()="IBAN"]'
            ) ?: $this->text($xpath, $detail,
                './*[local-name()="RltdPties"]/*[local-name()="DbtrAcct"]/*[local-name()="Id"]/*[local-name()="Othr"]/*[local-name()="Id"]'
            );
        }

        $title = TransferTitle::parse($reference !== '' ? $reference : $addtl);

        return [
            'amount' => $amount,
            'currency' => $currency,
            'transaction_date' => $date,
            'sender_name' => $this->clean($sender),
            'sender_account' => $this->account($senderAccount),
            'recipient_account' => $recipientAccount,
            'reference' => $title['reference'],
            'raw_payload' => array_merge([
                'parser' => 'camt053',
                'format' => 'camt053',
                'source_file' => $filename,
                'statement' => $statementRef,
                'entry_reference' => $this->text($xpath, $entry, './*[local-name()="NtryRef"]'),
                'end_to_end_id' => $endToEnd,
                'additional_information' => $addtl ?: null,
            ], $title['meta']),
        ];
    }

    /**
     * @return array<int, DOMNode>
     */
    private function nodes(DOMXPath $xpath, string $query, ?DOMNode $context = null): array
    {
        $result = $xpath->query($query, $context);
        $nodes = [];

        if ($result !== false) {
            foreach ($result as $node) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    private function node(DOMXPath $xpath, string $query, ?DOMNode $context = null): ?DOMNode
    {
        $result = $xpath->query($query, $context);

        return $result !== false && $result->length > 0 ? $result->item(0) : null;
    }

    private function text(DOMXPath $xpath, ?DOMNode $context, string $query): string
    {
        $node = $this->node($xpath, $query, $context);

        return $node ? trim((string) $node->textContent) : '';
    }

    /**
     * @return array<int, string>
     */
    private function texts(DOMXPath $xpath, string $query, ?DOMNode $context = null): array
    {
        return array_values(array_filter(array_map(
            fn (DOMNode $node): string => trim((string) $node->textContent),
            $this->nodes($xpath, $query, $context)
        ), fn (string $value): bool => $value !== ''));
    }

    private function date(string $value): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})T/', $value, $match)) {
            return $match[1];
        }

        return null;
    }

    private function clean(?string $value): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return $value !== '' ? $value : null;
    }

    private function account(?string $value): ?string
    {
        $normalized = preg_replace('/[^A-Za-z0-9]/', '', (string) $value) ?? '';

        return $normalized !== '' ? strtoupper($normalized) : null;
    }
}
