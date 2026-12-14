<?php

namespace Tests\Feature;

use App\Actions\Accounting\CreateJournal;
use App\Filament\Owner\Pages\ManualJournal as OwnerManualJournal;
use App\Models\ActivityLog;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class Fin011ManualJournalValidationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->owner = User::factory()
            ->for($this->tenant)
            ->withRole('tenant_owner')
            ->create();

        $this->actingAs($this->owner);

        Filament::setCurrentPanel('owner');
        Filament::setTenant($this->tenant);
    }

    public function test_owner_can_post_a_balanced_manual_journal_through_the_filament_5_page_and_audit_it(): void
    {
        $undoRepeaterFake = Repeater::fake();

        try {
            Livewire::test(OwnerManualJournal::class)
                ->fillForm([
                    'journalDate' => '2026-12-12 10:30',
                    'branchId' => '',
                    'description' => 'FIN-011 — Penyesuaian saldo awal',
                    'referenceType' => 'opening_balance',
                    'referenceId' => '11011',
                    'entries' => [
                        [
                            'account_code' => '1000',
                            'debit' => '100000.00',
                            'credit' => '0.00',
                        ],
                        [
                            'account_code' => '3000',
                            'debit' => '0.00',
                            'credit' => '100000.00',
                        ],
                    ],
                ])
                ->call('createJournal')
                ->assertHasNoFormErrors()
                ->assertNotified('Jurnal manual berhasil disimpan');
        } finally {
            $undoRepeaterFake();
        }

        $journal = Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('reference_type', 'opening_balance')
            ->where('reference_id', 11011)
            ->sole();

        $this->assertNull($journal->branch_id);
        $this->assertSame('FIN-011 — Penyesuaian saldo awal', $journal->description);
        $this->assertSame($this->owner->getKey(), $journal->created_by);
        $this->assertSame('2026-12-12 10:30:00', $journal->journal_date->format('Y-m-d H:i:s'));

        $lines = $journal->entries()
            ->with('account')
            ->get()
            ->mapWithKeys(fn (JournalEntry $entry): array => [
                $entry->account->code => [
                    'debit' => (string) $entry->debit,
                    'credit' => (string) $entry->credit,
                ],
            ])
            ->all();

        ksort($lines);

        $this->assertSame([
            '1000' => ['debit' => '100000.00', 'credit' => '0.00'],
            '3000' => ['debit' => '0.00', 'credit' => '100000.00'],
        ], $lines);

        $this->assertSame(
            '100000.00',
            number_format((float) $journal->entries()->sum('debit'), 2, '.', ''),
        );
        $this->assertSame(
            '100000.00',
            number_format((float) $journal->entries()->sum('credit'), 2, '.', ''),
        );

        $this->assertDatabaseHas('activity_logs', [
            'tenant_id' => $this->tenant->getKey(),
            'user_id' => $this->owner->getKey(),
            'action' => 'accounting.journal_created',
            'subject_type' => Journal::class,
            'subject_id' => $journal->getKey(),
        ]);

        $audit = ActivityLog::query()
            ->where('subject_type', Journal::class)
            ->where('subject_id', $journal->getKey())
            ->where('action', 'accounting.journal_created')
            ->sole();

        $this->assertNotNull($audit->created_at);
        $this->assertSame('opening_balance', $audit->properties['reference_type']);
        $this->assertSame(11011, $audit->properties['reference_id']);
    }

    public function test_create_journal_action_accepts_a_balanced_multi_line_journal(): void
    {
        $journal = app(CreateJournal::class)->handle(
            tenantId: $this->tenant->getKey(),
            branchId: null,
            journalDate: now(),
            referenceType: null,
            referenceId: null,
            description: 'Jurnal manual multi-line',
            entries: [
                ['account_code' => '1000', 'debit' => '100000.00', 'credit' => '0.00'],
                ['account_code' => '1100', 'debit' => '0.00', 'credit' => '40000.00'],
                ['account_code' => '3000', 'debit' => '0.00', 'credit' => '60000.00'],
            ],
            createdBy: $this->owner->getKey(),
        );

        $this->assertModelExists($journal);
        $this->assertCount(3, $journal->entries);
        $this->assertSame('100000.00', number_format((float) $journal->entries->sum('debit'), 2, '.', ''));
        $this->assertSame('100000.00', number_format((float) $journal->entries->sum('credit'), 2, '.', ''));
    }

    public function test_unbalanced_manual_journal_is_rejected_without_header_or_partial_lines(): void
    {
        try {
            app(CreateJournal::class)->handle(
                tenantId: $this->tenant->getKey(),
                branchId: null,
                journalDate: now(),
                referenceType: null,
                referenceId: null,
                description: 'Jurnal tidak balance',
                entries: [
                    ['account_code' => '1000', 'debit' => '100000.00', 'credit' => '0.00'],
                    ['account_code' => '3000', 'debit' => '0.00', 'credit' => '99999.00'],
                ],
                createdBy: $this->owner->getKey(),
            );

            $this->fail('An unbalanced manual journal must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(
                'Total debit dan kredit harus sama dan lebih besar dari nol.',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseCount('journals', 0);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_manual_journal_rejects_group_inactive_and_foreign_tenant_accounts(): void
    {
        $inactiveAccount = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', '1100')
            ->firstOrFail();

        $inactiveAccount->update(['is_active' => false]);

        // Create the foreign tenant fixture without the first tenant's authenticated
        // owner. TenantWriteGuard correctly blocks cross-tenant model writes.
        Auth::logout();

        try {
            $foreignTenant = Tenant::factory()->create();

            ChartOfAccount::withoutGlobalScope('tenant')->create([
                'tenant_id' => $foreignTenant->getKey(),
                'code' => '9999',
                'name' => 'Foreign tenant account',
                'account_type' => 'asset',
                'is_group' => false,
                'is_system' => false,
                'is_active' => true,
            ]);
        } finally {
            Auth::login($this->owner);
        }

        $invalidEntries = [
            [
                ['account_code' => 'G110', 'debit' => '10000.00', 'credit' => '0.00'],
                ['account_code' => '3000', 'debit' => '0.00', 'credit' => '10000.00'],
            ],
            [
                ['account_code' => '1000', 'debit' => '10000.00', 'credit' => '0.00'],
                ['account_code' => '1100', 'debit' => '0.00', 'credit' => '10000.00'],
            ],
            [
                ['account_code' => '9999', 'debit' => '10000.00', 'credit' => '0.00'],
                ['account_code' => '3000', 'debit' => '0.00', 'credit' => '10000.00'],
            ],
        ];

        foreach ($invalidEntries as $entries) {
            try {
                app(CreateJournal::class)->handle(
                    tenantId: $this->tenant->getKey(),
                    branchId: null,
                    journalDate: now(),
                    referenceType: null,
                    referenceId: null,
                    description: 'Invalid account journal',
                    entries: $entries,
                    createdBy: $this->owner->getKey(),
                );

                $this->fail('Group, inactive, and foreign-tenant accounts must be rejected.');
            } catch (DomainException) {
                // Each invalid account set must fail before a journal is persisted.
            }
        }

        $this->assertDatabaseCount('journals', 0);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_manual_journal_requires_exactly_one_non_negative_side_per_line(): void
    {
        $invalidEntries = [
            [
                ['account_code' => '1000', 'debit' => '100.00', 'credit' => '100.00'],
                ['account_code' => '3000', 'debit' => '0.00', 'credit' => '200.00'],
            ],
            [
                ['account_code' => '1000', 'debit' => '0.00', 'credit' => '0.00'],
                ['account_code' => '3000', 'debit' => '100.00', 'credit' => '0.00'],
            ],
            [
                ['account_code' => '1000', 'debit' => '-100.00', 'credit' => '0.00'],
                ['account_code' => '3000', 'debit' => '0.00', 'credit' => '-100.00'],
            ],
        ];

        foreach ($invalidEntries as $entries) {
            try {
                app(CreateJournal::class)->handle(
                    tenantId: $this->tenant->getKey(),
                    branchId: null,
                    journalDate: now(),
                    referenceType: null,
                    referenceId: null,
                    description: 'Invalid journal line',
                    entries: $entries,
                    createdBy: $this->owner->getKey(),
                );

                $this->fail('Invalid debit/credit line values must be rejected.');
            } catch (DomainException) {
                // Invalid line combinations must fail before persistence.
            }
        }

        $this->assertDatabaseCount('journals', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_manual_journal_rejects_a_single_line_and_an_empty_account_code(): void
    {
        $invalidCases = [
            [
                ['account_code' => '1000', 'debit' => '10000.00', 'credit' => '0.00'],
            ],
            [
                ['account_code' => '', 'debit' => '10000.00', 'credit' => '0.00'],
                ['account_code' => '3000', 'debit' => '0.00', 'credit' => '10000.00'],
            ],
        ];

        foreach ($invalidCases as $entries) {
            try {
                app(CreateJournal::class)->handle(
                    tenantId: $this->tenant->getKey(),
                    branchId: null,
                    journalDate: now(),
                    referenceType: null,
                    referenceId: null,
                    description: 'Invalid journal structure',
                    entries: $entries,
                    createdBy: $this->owner->getKey(),
                );

                $this->fail('A journal with a single line or empty account code must be rejected.');
            } catch (DomainException) {
                // Invalid journal structures must fail before persistence.
            }
        }

        $this->assertDatabaseCount('journals', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_failure_while_persisting_the_last_line_rolls_back_header_lines_and_audit(): void
    {
        $attempts = 0;
        $eventName = 'eloquent.creating: '.JournalEntry::class;

        Event::listen($eventName, function (Model $entry) use (&$attempts): void {
            $attempts++;

            if ($attempts === 2) {
                throw new RuntimeException('Simulated failure on the final journal line.');
            }
        });

        try {
            app(CreateJournal::class)->handle(
                tenantId: $this->tenant->getKey(),
                branchId: null,
                journalDate: now(),
                referenceType: null,
                referenceId: null,
                description: 'Journal should roll back',
                entries: [
                    ['account_code' => '1000', 'debit' => '100000.00', 'credit' => '0.00'],
                    ['account_code' => '3000', 'debit' => '0.00', 'credit' => '100000.00'],
                ],
                createdBy: $this->owner->getKey(),
            );

            $this->fail('The simulated final-line failure should be propagated.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure on the final journal line.', $exception->getMessage());
        } finally {
            Event::forget($eventName);
        }

        $this->assertSame(2, $attempts);
        $this->assertDatabaseCount('journals', 0);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_retrying_the_same_manual_journal_reference_and_payload_does_not_duplicate_it(): void
    {
        $payload = [
            'tenantId' => $this->tenant->getKey(),
            'branchId' => null,
            'journalDate' => now(),
            'referenceType' => 'manual_adjustment',
            'referenceId' => 11012,
            'description' => 'Retry-safe manual adjustment',
            'entries' => [
                ['account_code' => '1000', 'debit' => '25000.00', 'credit' => '0.00'],
                ['account_code' => '3000', 'debit' => '0.00', 'credit' => '25000.00'],
            ],
            'createdBy' => $this->owner->getKey(),
        ];

        $first = app(CreateJournal::class)->handle(...$payload);
        $second = app(CreateJournal::class)->handle(...$payload);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertDatabaseCount('journals', 1);
        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertDatabaseCount('activity_logs', 1);
    }
}
