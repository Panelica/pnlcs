<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\LegalDocuments;
use PHPUnit\Framework\TestCase;

final class LegalDocumentsTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $documents = [
        'terms' => [
            'tr' => ['Kullanım Koşulları', 'Türkçe açıklama'],
            'en' => ['Terms of Service', 'English description'],
            'icon' => 'ri-file-text-line',
        ],
        'privacy' => [
            'en' => ['Privacy Policy', 'Privacy description'],
            'icon' => 'ri-lock-line',
        ],
    ];

    public function test_merge_adds_a_declared_locale_to_a_known_document(): void
    {
        $merged = LegalDocuments::merge($this->documents, [
            'documents' => [
                'terms' => ['pl' => ['Regulamin', 'Polski opis']],
                'privacy' => ['pl' => ['Prywatność', 'Opis prywatności']],
            ],
        ]);

        $this->assertSame(['Regulamin', 'Polski opis'], $merged['terms']['pl']);
        $this->assertSame(['Prywatność', 'Opis prywatności'], $merged['privacy']['pl']);
        $this->assertSame('ri-file-text-line', $merged['terms']['icon']);
    }

    public function test_merge_ignores_unknown_slugs_and_malformed_entries(): void
    {
        $merged = LegalDocuments::merge($this->documents, [
            'documents' => [
                'not-a-document' => ['pl' => ['Nope', 'Nope']],
                'terms' => [
                    'bad locale!' => ['Nope', 'Nope'],
                    'de' => ['only a title'],
                    'pl' => 'not an array',
                ],
            ],
        ]);

        $this->assertArrayNotHasKey('not-a-document', $merged);
        $this->assertArrayNotHasKey('de', $merged['terms']);
        $this->assertArrayNotHasKey('pl', $merged['terms']);
        $this->assertSame($this->documents, $merged);
    }

    public function test_locale_uses_a_declared_locale_and_falls_back_to_tr_or_en(): void
    {
        $theme = ['locales' => ['pl']];

        $this->assertSame('pl', LegalDocuments::locale('pl', $theme));
        $this->assertSame('tr', LegalDocuments::locale('tr', $theme));
        $this->assertSame('en', LegalDocuments::locale('de', $theme));
        $this->assertSame('en', LegalDocuments::locale('pl', []));
    }

    public function test_revised_accepts_a_date_and_keeps_the_default_otherwise(): void
    {
        $this->assertSame('2026-11-28', LegalDocuments::revised('2026-08-30', ['revised' => '2026-11-28']));
        $this->assertSame('2026-08-30', LegalDocuments::revised('2026-08-30', ['revised' => 'not a date']));
        $this->assertSame('2026-08-30', LegalDocuments::revised('2026-08-30', []));
    }
}
