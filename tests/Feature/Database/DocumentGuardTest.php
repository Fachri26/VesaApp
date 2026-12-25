<?php

namespace Tests\Feature\Database;

use App\Exceptions\Documents\DocumentLockedException;
use App\Exceptions\Documents\InvalidTransitionException;
use App\Exceptions\Documents\PaymentRejectedException;
use App\Models\Client;
use App\Services\Documents\DocumentStateMachine;
use App\Services\Documents\PaymentLedger;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use PDOException;
use Tests\TestCase;

class DocumentGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_peran_aplikasi_menolak_perubahan_langsung_dokumen_terkunci_dan_menegakkan_hak_akses(): void
    {
        $pdo = $this->appConnection();

        try {
            $clientId = $this->insert($pdo, "INSERT INTO clients (type, name) VALUES ('perorangan', ?)", ['Klien Uji']);
            $documentId = $this->insert($pdo, <<<'SQL'
                INSERT INTO documents (type, client_id, issued_on, due_on, total, status, version)
                VALUES ('invoice', ?, '2026-12-10', '2026-12-17', CAST(? AS numeric), 'Draft', 1)
            SQL, [$clientId, '575000']);
            $itemId = $this->insert($pdo, <<<'SQL'
                INSERT INTO document_items (document_id, type, description, qty, unit_price, position)
                VALUES (?, 'jasa', 'Servis laptop', CAST(? AS numeric), CAST(? AS numeric), 0)
            SQL, [$documentId, '1', '575000']);

            $number = $this->finalizeDraft($pdo, $documentId, 'admin@contoh.test');

            $this->assertSame('001/VC/XII/2026', $number);
            $this->assertSame('Terkirim', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$documentId]));
            $this->assertSame('2', (string) $this->scalar($pdo, 'SELECT version FROM documents WHERE id = ?', [$documentId]));
            $this->assertSame('2', (string) $this->scalar($pdo, 'SELECT version FROM document_snapshots WHERE document_id = ?', [$documentId]));
            $this->assertSame('1', (string) $this->scalar($pdo, "SELECT COUNT(*) FROM audit_logs WHERE action = 'finalized' AND entry_id = ?", [$documentId]));

            $this->assertRejected($pdo, 'UPDATE documents SET total = 1 WHERE id = ?', [$documentId], 'VD001', 'DOCUMENT_LOCKED');
            $this->assertRejected($pdo, 'DELETE FROM documents WHERE id = ?', [$documentId], 'VD001', 'DOCUMENT_LOCKED');
            $this->assertRejected($pdo, 'UPDATE document_items SET unit_price = 1 WHERE id = ?', [$itemId], 'VD001', 'DOCUMENT_LOCKED');
            $this->assertRejected($pdo, <<<'SQL'
                INSERT INTO document_items (document_id, type, description, qty, unit_price, position)
                VALUES (?, 'jasa', 'Item baru', CAST(? AS numeric), CAST(? AS numeric), 1)
            SQL, [$documentId, '1', '1000'], 'VD001', 'DOCUMENT_LOCKED');
            $this->assertRejected($pdo, 'DELETE FROM document_items WHERE id = ?', [$itemId], 'VD001', 'DOCUMENT_LOCKED');

            $this->assertRejected($pdo, "UPDATE document_snapshots SET data = '{}'::jsonb WHERE document_id = ?", [$documentId], '42501');
            $this->assertRejected($pdo, 'DELETE FROM document_snapshots WHERE document_id = ?', [$documentId], '42501');

            $paymentId = $this->insert($pdo, <<<'SQL'
                INSERT INTO payments (invoice_id, paid_on, amount, method, category)
                VALUES (?, '2026-12-18', CAST(? AS numeric), 'transfer', NULL)
            SQL, [$documentId, '200000']);
            $this->assertRejected($pdo, 'UPDATE payments SET amount = 1 WHERE id = ?', [$paymentId], '42501');
            $this->assertRejected($pdo, 'DELETE FROM payments WHERE id = ?', [$paymentId], '42501');

            $this->assertRejected($pdo, <<<'SQL'
                INSERT INTO document_edit_grants (txid, document_id, mode, actor)
                VALUES (pg_current_xact_id(), ?, 'finalisasi', 'palsu')
            SQL, [$documentId], '42501');
            $this->assertRejected($pdo, 'DELETE FROM document_edit_grants', [], '42501');
            $this->assertRejected($pdo, 'SELECT public.fn_document_prune_edit_grants()', [], '42501');
        } finally {
            $this->rollback($pdo);
        }
    }

    public function test_transisi_sah_dan_tidak_sah_lewat_fungsi(): void
    {
        $pdo = $this->appConnection();

        try {
            $clientId = $this->insert($pdo, "INSERT INTO clients (type, name) VALUES ('perorangan', ?)", ['Klien Quote']);
            $quoteId = $this->insert($pdo, <<<'SQL'
                INSERT INTO documents (type, client_id, issued_on, total, status, version)
                VALUES ('quote', ?, '2026-12-10', CAST(? AS numeric), 'Draft', 1)
            SQL, [$clientId, '500000']);
            $number = $this->finalizeDraft($pdo, $quoteId, 'admin@contoh.test');
            $this->assertSame('SP-001/VC/XII/2026', $number);

            $this->scalar($pdo, "SELECT public.fn_document_transition(?, 'Disetujui', ?, ?)", [$quoteId, 'admin@contoh.test', 'Klien setuju']);

            $this->assertSame('Disetujui', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$quoteId]));
            $this->assertSame('3', (string) $this->scalar($pdo, 'SELECT version FROM documents WHERE id = ?', [$quoteId]));
            $this->assertSame('1', (string) $this->scalar($pdo, "SELECT COUNT(*) FROM audit_logs WHERE action = 'status_changed' AND entry_id = ?", [$quoteId]));
            $auditChanges = json_decode((string) $this->scalar($pdo, "SELECT changes FROM audit_logs WHERE action = 'status_changed' AND entry_id = ?", [$quoteId]), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('Terkirim', $auditChanges['from']);
            $this->assertSame('Disetujui', $auditChanges['to']);
            $this->assertSame('Klien setuju', $auditChanges['reason']);

            $secondQuoteId = $this->insert($pdo, <<<'SQL'
                INSERT INTO documents (type, client_id, issued_on, total, status, version)
                VALUES ('quote', ?, '2026-12-10', CAST(? AS numeric), 'Draft', 1)
            SQL, [$clientId, '250000']);
            $this->finalizeDraft($pdo, $secondQuoteId, 'admin@contoh.test');
            $this->scalar($pdo, "SELECT public.fn_document_transition(?, 'Ditolak', ?, ?)", [$secondQuoteId, 'admin@contoh.test', 'Terlalu mahal']);

            $this->assertRejected($pdo, "SELECT public.fn_document_transition(?, 'Disetujui', ?, ?)", [$secondQuoteId, 'admin@contoh.test', 'Coba lagi'], 'VD002', 'INVALID_TRANSITION');

            $invoiceId = $this->insert($pdo, <<<'SQL'
                INSERT INTO documents (type, client_id, issued_on, due_on, total, status, version)
                VALUES ('invoice', ?, '2026-12-10', '2026-12-17', CAST(? AS numeric), 'Draft', 1)
            SQL, [$clientId, '575000']);
            $this->finalizeDraft($pdo, $invoiceId, 'admin@contoh.test');

            $this->assertRejected($pdo, "SELECT public.fn_document_transition(?, 'Lunas', ?, ?)", [$invoiceId, 'admin@contoh.test', 'Langsung lunas'], 'VD002', 'INVALID_TRANSITION');
            $this->scalar($pdo, "SELECT public.fn_document_transition(?, 'Dibatalkan', ?, ?)", [$invoiceId, 'admin@contoh.test', 'Batal tanpa pembayaran']);
            $this->assertSame('Dibatalkan', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$invoiceId]));
        } finally {
            $this->rollback($pdo);
        }
    }

    public function test_pembayaran_tambah_saja_pembalik_dan_status_turunan(): void
    {
        $pdo = $this->appConnection();

        try {
            $clientId = $this->insert($pdo, "INSERT INTO clients (type, name) VALUES ('perorangan', ?)", ['Klien Bayar']);
            $invoiceId = $this->insert($pdo, <<<'SQL'
                INSERT INTO documents (type, client_id, issued_on, due_on, total, status, version)
                VALUES ('invoice', ?, '2026-12-10', '2026-12-17', CAST(? AS numeric), 'Draft', 1)
            SQL, [$clientId, '575000']);
            $this->finalizeDraft($pdo, $invoiceId, 'admin@contoh.test');

            $firstPaymentId = $this->insert($pdo, <<<'SQL'
                INSERT INTO payments (invoice_id, paid_on, amount, method, category)
                VALUES (?, '2026-12-18', CAST(? AS numeric), 'transfer', NULL)
            SQL, [$invoiceId, '200000']);

            $this->assertSame('Dibayar sebagian', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$invoiceId]));
            $this->assertSame('3', (string) $this->scalar($pdo, 'SELECT version FROM documents WHERE id = ?', [$invoiceId]));
            $this->assertSame('1', (string) $this->scalar($pdo, "SELECT COUNT(*) FROM audit_logs WHERE action = 'payment_recorded' AND entry_id = ?", [$invoiceId]));

            $this->assertRejected($pdo, <<<'SQL'
                INSERT INTO payments (invoice_id, paid_on, amount, method, category, is_overpayment)
                VALUES (?, '2026-12-19', CAST(? AS numeric), 'transfer', NULL, false)
            SQL, [$invoiceId, '500000'], 'VD003', 'PAYMENT_REJECTED');
            $this->assertSame('1', (string) $this->scalar($pdo, 'SELECT COUNT(*) FROM payments WHERE invoice_id = ?', [$invoiceId]));

            $this->insert($pdo, <<<'SQL'
                INSERT INTO payments (invoice_id, paid_on, amount, method, category, is_overpayment)
                VALUES (?, '2026-12-19', CAST(? AS numeric), 'transfer', NULL, true)
            SQL, [$invoiceId, '500000']);

            $this->assertSame('Lunas', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$invoiceId]));
            $this->assertSame('4', (string) $this->scalar($pdo, 'SELECT version FROM documents WHERE id = ?', [$invoiceId]));
            $this->assertSame('700000', (string) $this->scalar($pdo, 'SELECT COALESCE(SUM(CASE WHEN reversal_of_id IS NULL THEN amount ELSE -amount END), 0) FROM payments WHERE invoice_id = ?', [$invoiceId]));
            $this->assertRejected($pdo, <<<'SQL'
                INSERT INTO payments (invoice_id, paid_on, amount, method, category)
                VALUES (?, '2026-12-20', CAST(? AS numeric), 'tunai', NULL)
            SQL, [$invoiceId, '10000'], 'VD003', 'PAYMENT_REJECTED');

            $directPaymentId = $this->insert($pdo, <<<'SQL'
                INSERT INTO payments (invoice_id, paid_on, amount, method, category)
                VALUES (NULL, '2026-12-18', CAST(? AS numeric), 'tunai', 'servis_langsung')
            SQL, ['300000']);
            $directReversalId = (int) $this->scalar($pdo, 'SELECT public.fn_payment_reverse(?, ?, ?)', [$directPaymentId, 'admin@contoh.test', 'Salah catat penjualan']);

            $this->assertSame('servis_langsung', $this->scalar($pdo, 'SELECT category FROM payments WHERE id = ?', [$directReversalId]));
            $this->assertSame('300000', (string) $this->scalar($pdo, 'SELECT amount FROM payments WHERE id = ?', [$directReversalId]));
            $this->assertSame('Salah catat penjualan', $this->scalar($pdo, 'SELECT notes FROM payments WHERE id = ?', [$directReversalId]));
            $this->assertFalse((bool) $this->scalar($pdo, 'SELECT is_overpayment FROM payments WHERE id = ?', [$directReversalId]));
            $this->assertSame('1', (string) $this->scalar($pdo, "SELECT COUNT(*) FROM audit_logs WHERE action = 'payment_reversed' AND entry_type = 'payment' AND entry_id = ?", [$directPaymentId]));

            $this->assertRejected($pdo, 'SELECT public.fn_payment_reverse(?, ?, ?)', [$directPaymentId, 'admin@contoh.test', 'Balik lagi'], 'VD003', 'PAYMENT_REJECTED');
            $this->assertRejected($pdo, 'SELECT public.fn_payment_reverse(?, ?, ?)', [$directReversalId, 'admin@contoh.test', 'Balik pembalik'], 'VD003', 'PAYMENT_REJECTED');

            $secondInvoiceId = $this->insert($pdo, <<<'SQL'
                INSERT INTO documents (type, client_id, issued_on, due_on, total, status, version)
                VALUES ('invoice', ?, '2026-12-10', '2026-12-17', CAST(? AS numeric), 'Draft', 1)
            SQL, [$clientId, '575000']);
            $this->finalizeDraft($pdo, $secondInvoiceId, 'admin@contoh.test');
            $secondPaymentId = $this->insert($pdo, <<<'SQL'
                INSERT INTO payments (invoice_id, paid_on, amount, method, category)
                VALUES (?, '2026-12-18', CAST(? AS numeric), 'tunai', NULL)
            SQL, [$secondInvoiceId, '200000']);

            $this->assertRejected($pdo, "SELECT public.fn_document_transition(?, 'Dibatalkan', ?, ?)", [$secondInvoiceId, 'admin@contoh.test', 'Batal'], 'VD002', 'INVALID_TRANSITION');

            $this->scalar($pdo, 'SELECT public.fn_payment_reverse(?, ?, ?)', [$secondPaymentId, 'admin@contoh.test', 'Pembayaran dikembalikan']);
            $this->assertSame('Terkirim', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$secondInvoiceId]));
            $this->assertSame('4', (string) $this->scalar($pdo, 'SELECT version FROM documents WHERE id = ?', [$secondInvoiceId]));
            $this->assertSame('0', (string) $this->scalar($pdo, 'SELECT COALESCE(SUM(CASE WHEN reversal_of_id IS NULL THEN amount ELSE -amount END), 0) FROM payments WHERE invoice_id = ?', [$secondInvoiceId]));

            $this->scalar($pdo, "SELECT public.fn_document_transition(?, 'Dibatalkan', ?, ?)", [$secondInvoiceId, 'admin@contoh.test', 'Batal setelah nol']);
            $this->assertSame('Dibatalkan', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$secondInvoiceId]));

            $this->assertRejected($pdo, <<<'SQL'
                INSERT INTO payments (invoice_id, paid_on, amount, method, category)
                VALUES (?, '2026-12-20', CAST(? AS numeric), 'tunai', NULL)
            SQL, [$secondInvoiceId, '100000'], 'VD003', 'PAYMENT_REJECTED');

            // Nomor yang dialokasikan lalu rollback tidak terpakai.
            $thirdInvoiceId = $this->insert($pdo, <<<'SQL'
                INSERT INTO documents (type, client_id, issued_on, due_on, total, status, version)
                VALUES ('invoice', ?, '2026-12-10', '2026-12-17', CAST(? AS numeric), 'Draft', 1)
            SQL, [$clientId, '575000']);
            $pdo->exec('SAVEPOINT uji_rollback_nomor');
            $firstNumber = (string) $this->scalar($pdo, 'SELECT public.fn_document_allocate_number(?, ?)', [$thirdInvoiceId, 'admin@contoh.test']);
            $pdo->exec('ROLLBACK TO SAVEPOINT uji_rollback_nomor');
            $pdo->exec('RELEASE SAVEPOINT uji_rollback_nomor');
            $secondNumber = (string) $this->scalar($pdo, 'SELECT public.fn_document_allocate_number(?, ?)', [$thirdInvoiceId, 'admin@contoh.test']);
            $this->assertSame($firstNumber, $secondNumber);
        } finally {
            $this->rollback($pdo);
        }
    }

    public function test_buka_kunci_sunting_dan_finalisasi_ulang(): void
    {
        $pdo = $this->appConnection();

        try {
            $clientId = $this->insert($pdo, "INSERT INTO clients (type, name) VALUES ('perorangan', ?)", ['Klien Kunci']);
            $documentId = $this->insert($pdo, <<<'SQL'
                INSERT INTO documents (type, client_id, issued_on, due_on, total, status, version)
                VALUES ('invoice', ?, '2026-12-10', '2026-12-17', CAST(? AS numeric), 'Draft', 1)
            SQL, [$clientId, '575000']);
            $itemId = $this->insert($pdo, <<<'SQL'
                INSERT INTO document_items (document_id, type, description, qty, unit_price, position)
                VALUES (?, 'jasa', 'Servis laptop', CAST(? AS numeric), CAST(? AS numeric), 0)
            SQL, [$documentId, '1', '575000']);
            $number = $this->finalizeDraft($pdo, $documentId, 'admin@contoh.test');

            $this->assertRejected($pdo, 'SELECT public.fn_document_begin_edit(?, ?, ?)', [$documentId, 'admin@contoh.test', 'Coba sunting'], 'VD001', 'DOCUMENT_LOCKED');
            $this->assertRejected($pdo, 'SELECT public.fn_document_unlock(?, ?, ?)', [$documentId, 'admin@contoh.test', '   '], 'VD004', 'VALIDATION_FAILED');

            $this->scalar($pdo, 'SELECT public.fn_document_unlock(?, ?, ?)', [$documentId, 'admin@contoh.test', 'Koreksi harga pekerjaan']);
            $this->assertNotNull($this->scalar($pdo, 'SELECT unlocked_at FROM documents WHERE id = ?', [$documentId]));
            $this->assertSame('admin@contoh.test', $this->scalar($pdo, 'SELECT unlocked_by FROM documents WHERE id = ?', [$documentId]));
            $this->assertSame('3', (string) $this->scalar($pdo, 'SELECT version FROM documents WHERE id = ?', [$documentId]));
            $this->assertSame('1', (string) $this->scalar($pdo, "SELECT COUNT(*) FROM audit_logs WHERE action = 'unlocked' AND entry_id = ?", [$documentId]));

            $this->assertRejected($pdo, 'UPDATE documents SET total = 1 WHERE id = ?', [$documentId], 'VD001', 'DOCUMENT_LOCKED');
            $this->assertRejected($pdo, 'UPDATE document_items SET unit_price = 1 WHERE id = ?', [$itemId], 'VD001', 'DOCUMENT_LOCKED');
            $this->assertRejected($pdo, <<<'SQL'
                INSERT INTO document_items (document_id, type, description, qty, unit_price, position)
                VALUES (?, 'jasa', 'Item baru', CAST(? AS numeric), CAST(? AS numeric), 1)
            SQL, [$documentId, '1', '1000'], 'VD001', 'DOCUMENT_LOCKED');

            $this->scalar($pdo, 'SELECT public.fn_document_begin_edit(?, ?, ?)', [$documentId, 'admin@contoh.test', 'Ubah item dan total']);
            $this->assertSame('1', (string) $this->scalar($pdo, "SELECT COUNT(*) FROM audit_logs WHERE action = 'edit_started' AND entry_id = ?", [$documentId]));

            $pdo->prepare('UPDATE documents SET total = CAST(? AS numeric), version = version + 1, updated_at = clock_timestamp() WHERE id = ?')
                ->execute(['600000', $documentId]);
            $pdo->prepare('UPDATE document_items SET unit_price = CAST(? AS numeric), updated_at = clock_timestamp() WHERE id = ?')
                ->execute(['600000', $itemId]);
            $this->assertSame('4', (string) $this->scalar($pdo, 'SELECT version FROM documents WHERE id = ?', [$documentId]));
            $this->assertSame('600000', (string) $this->scalar($pdo, 'SELECT total FROM documents WHERE id = ?', [$documentId]));

            $this->scalar($pdo, 'SELECT public.fn_document_finalize(?, ?, CAST(? AS jsonb), ?, ?)', [$documentId, $number, '{"versi":2}', null, 'admin@contoh.test']);
            $this->assertNull($this->scalar($pdo, 'SELECT unlocked_at FROM documents WHERE id = ?', [$documentId]));
            $this->assertNull($this->scalar($pdo, 'SELECT unlocked_by FROM documents WHERE id = ?', [$documentId]));
            $this->assertSame('5', (string) $this->scalar($pdo, 'SELECT version FROM documents WHERE id = ?', [$documentId]));
            $this->assertSame('Terkirim', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$documentId]));
            $this->assertSame('2', (string) $this->scalar($pdo, 'SELECT COUNT(*) FROM document_snapshots WHERE document_id = ?', [$documentId]));
            $this->assertSame('5', (string) $this->scalar($pdo, 'SELECT version FROM document_snapshots WHERE document_id = ? AND version = 5', [$documentId]));
            $this->assertSame('1', (string) $this->scalar($pdo, "SELECT COUNT(*) FROM audit_logs WHERE action = 'refinalized' AND entry_id = ?", [$documentId]));

            $this->assertRejected($pdo, 'UPDATE documents SET total = 1, version = version + 1, updated_at = clock_timestamp() WHERE id = ?', [$documentId], 'VD001', 'DOCUMENT_LOCKED');
        } finally {
            $this->rollback($pdo);
        }
    }

    public function test_trigger_menolak_snapshot_dan_pembayaran_diubah_dihapus_bahkan_oleh_pemilik(): void
    {
        $client = Client::factory()->create();
        $documentId = (int) DB::table('documents')->insertGetId([
            'type' => 'invoice',
            'number' => 'INV-001/VC/XII/2026',
            'client_id' => $client->id,
            'issued_on' => '2026-12-10',
            'due_on' => '2026-12-17',
            'total' => DB::raw('575000'),
            'status' => 'Terkirim',
            'version' => 1,
        ]);

        $this->assertLaravelRejected(
            fn () => DB::table('document_snapshots')->insert([
                'document_id' => $documentId,
                'version' => 2,
                'data' => json_encode(['uji' => true], JSON_THROW_ON_ERROR),
                'created_at' => now('UTC'),
            ]),
            'VD001',
            'DOCUMENT_LOCKED',
        );

        DB::statement("SELECT public.fn_document_add_grant(?, 'finalisasi', 'uji', 'fixture', NULL)", [$documentId]);
        DB::table('document_snapshots')->insert([
            'document_id' => $documentId,
            'version' => 2,
            'data' => json_encode(['uji' => true], JSON_THROW_ON_ERROR),
            'created_at' => now('UTC'),
        ]);

        $this->assertLaravelRejected(fn () => DB::table('document_snapshots')->where('document_id', $documentId)->update(['pdf_path' => 'x']), 'VD001', 'DOCUMENT_LOCKED');
        $this->assertLaravelRejected(fn () => DB::table('document_snapshots')->where('document_id', $documentId)->delete(), 'VD001', 'DOCUMENT_LOCKED');

        $paymentId = (int) DB::table('payments')->insertGetId([
            'invoice_id' => $documentId,
            'paid_on' => '2026-12-18',
            'amount' => DB::raw('200000'),
            'method' => 'transfer',
            'category' => null,
            'is_overpayment' => false,
        ]);

        $this->assertLaravelRejected(fn () => DB::table('payments')->where('id', $paymentId)->update(['amount' => 1]), 'VD003', 'PAYMENT_REJECTED');
        $this->assertLaravelRejected(fn () => DB::table('payments')->where('id', $paymentId)->delete(), 'VD003', 'PAYMENT_REJECTED');
    }

    public function test_dp_pada_draft_dan_finalisasi_kwitansi(): void
    {
        $pdo = $this->appConnection();

        try {
            $clientId = $this->insert($pdo, "INSERT INTO clients (type, name) VALUES ('perorangan', ?)", ['Klien DP']);
            $invoiceId = $this->insert($pdo, <<<'SQL'
                INSERT INTO documents (type, client_id, issued_on, due_on, total, status, version)
                VALUES ('invoice', ?, '2026-12-10', '2026-12-17', CAST(? AS numeric), 'Draft', 1)
            SQL, [$clientId, '575000']);

            $this->assertRejected($pdo, 'SELECT public.fn_document_unlock(?, ?, ?)', [$invoiceId, 'admin@contoh.test', 'Draft tidak perlu'], 'VD002', 'INVALID_TRANSITION');

            $this->insert($pdo, <<<'SQL'
                INSERT INTO payments (invoice_id, paid_on, amount, method, category)
                VALUES (?, '2026-12-11', CAST(? AS numeric), 'transfer', NULL)
            SQL, [$invoiceId, '200000']);

            $this->assertSame('Draft', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$invoiceId]));
            $this->assertSame('1', (string) $this->scalar($pdo, 'SELECT version FROM documents WHERE id = ?', [$invoiceId]));
            $this->assertSame('1', (string) $this->scalar($pdo, "SELECT COUNT(*) FROM audit_logs WHERE action = 'payment_recorded' AND entry_id = ?", [$invoiceId]));

            $this->finalizeDraft($pdo, $invoiceId, 'admin@contoh.test');
            $this->assertSame('Dibayar sebagian', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$invoiceId]));
            $this->assertSame('2', (string) $this->scalar($pdo, 'SELECT version FROM documents WHERE id = ?', [$invoiceId]));

            $this->assertRejected($pdo, 'SELECT public.fn_document_finalize(?, ?, CAST(? AS jsonb), ?, ?)', [
                $invoiceId,
                '001/VC/XII/2026',
                '{}',
                null,
                'admin@contoh.test',
            ], 'VD001', 'DOCUMENT_LOCKED');

            $receiptId = $this->insert($pdo, <<<'SQL'
                INSERT INTO documents (type, client_id, issued_on, total, status, version)
                VALUES ('receipt', ?, '2026-12-10', CAST(? AS numeric), 'Draft', 1)
            SQL, [$clientId, '200000']);
            $receiptNumber = $this->finalizeDraft($pdo, $receiptId, 'admin@contoh.test');
            $this->assertSame('KW-001/VC/XII/2026', $receiptNumber);
            $this->assertSame('Terbit', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$receiptId]));

            $this->assertRejected($pdo, <<<'SQL'
                INSERT INTO payments (invoice_id, paid_on, amount, method, category)
                VALUES (?, '2026-12-12', CAST(? AS numeric), 'tunai', NULL)
            SQL, [$receiptId, '100000'], 'VD003', 'PAYMENT_REJECTED');

            $this->scalar($pdo, "SELECT public.fn_document_transition(?, 'Dibatalkan', ?, ?)", [$receiptId, 'admin@contoh.test', 'Kwitansi salah']);
            $this->assertSame('Dibatalkan', $this->scalar($pdo, 'SELECT status FROM documents WHERE id = ?', [$receiptId]));
        } finally {
            $this->rollback($pdo);
        }
    }

    public function test_pembungkus_menerjemahkan_sqlstate_ke_exception_domain(): void
    {
        $client = Client::factory()->create();
        $invoiceId = (int) DB::table('documents')->insertGetId([
            'type' => 'invoice',
            'client_id' => $client->id,
            'issued_on' => '2026-12-10',
            'due_on' => '2026-12-17',
            'total' => DB::raw('575000'),
            'status' => 'Draft',
            'version' => 1,
        ]);

        $state = app(DocumentStateMachine::class);
        $ledger = app(PaymentLedger::class);

        $number = DB::transaction(function () use ($state, $invoiceId): string {
            $number = $state->allocateNumber($invoiceId, 'admin@contoh.test');
            $state->finalize($invoiceId, $number, ['uji' => true], null, 'admin@contoh.test');

            return $number;
        });

        $this->assertStringEndsWith('/VC/XII/2026', $number);

        try {
            DB::transaction(fn () => DB::table('documents')->where('id', $invoiceId)->update(['total' => 1]));
            $this->fail('Update langsung dokumen Terkirim seharusnya ditolak.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('DOCUMENT_LOCKED', $exception->getMessage());
        }

        try {
            $state->transition($invoiceId, 'Disetujui', 'admin@contoh.test', 'Tidak sah');
            $this->fail('Transisi invoice ke Disetujui seharusnya ditolak.');
        } catch (InvalidTransitionException $exception) {
            $this->assertStringContainsString('tidak sah', $exception->getMessage());
        }

        try {
            $state->unlock($invoiceId, 'admin@contoh.test', '');
            $this->fail('Buka kunci tanpa alasan seharusnya ditolak.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('alasan wajib diisi', strtolower($exception->getMessage()));
        }

        try {
            $state->beginEdit($invoiceId, 'admin@contoh.test', 'Belum dibuka');
            $this->fail('Begin edit dokumen terkunci seharusnya ditolak.');
        } catch (DocumentLockedException $exception) {
            $this->assertStringContainsString('belum dibuka', $exception->getMessage());
        }

        $paymentId = (int) DB::table('payments')->insertGetId([
            'invoice_id' => $invoiceId,
            'paid_on' => '2026-12-18',
            'amount' => DB::raw('200000'),
            'method' => 'transfer',
            'category' => null,
            'is_overpayment' => false,
        ]);

        $this->assertSame(200000, $ledger->net($invoiceId));

        $reversalId = $ledger->reverse($paymentId, 'admin@contoh.test', 'Pembayaran dikembalikan');
        $this->assertGreaterThan(0, $reversalId);
        $this->assertSame(0, $ledger->net($invoiceId));

        try {
            $ledger->reverse($paymentId, 'admin@contoh.test', 'Balik lagi');
            $this->fail('Pembalikan kedua seharusnya ditolak.');
        } catch (PaymentRejectedException $exception) {
            $this->assertStringContainsString('sudah dibalik', $exception->getMessage());
        }

        DB::table('document_edit_grants')->insert([
            'txid' => DB::raw('pg_current_xact_id()'),
            'document_id' => $invoiceId,
            'mode' => 'sunting',
            'actor' => 'uji',
            'created_at' => now('UTC')->subDays(2),
        ]);
        $this->assertGreaterThanOrEqual(1, $state->pruneEditGrants());
    }

    private function appConnection(): PDO
    {
        $config = config('database.connections.pgsql');
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $config['host'],
            $config['port'],
            $config['database'],
        );

        $pdo = new PDO($dsn, 'vesa_app', 'vesa_app_dev', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->beginTransaction();

        return $pdo;
    }

    /**
     * @param  list<mixed>  $params
     */
    private function insert(PDO $pdo, string $sql, array $params = []): int
    {
        $statement = $pdo->prepare($sql.' RETURNING id');
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param  list<mixed>  $params
     */
    private function scalar(PDO $pdo, string $sql, array $params = []): mixed
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchColumn();
    }

    private function finalizeDraft(PDO $pdo, int $documentId, string $actor): string
    {
        $number = (string) $this->scalar($pdo, 'SELECT public.fn_document_allocate_number(?, ?)', [$documentId, $actor]);
        $this->scalar($pdo, 'SELECT public.fn_document_finalize(?, ?, CAST(? AS jsonb), ?, ?)', [
            $documentId,
            $number,
            json_encode(['uji' => true], JSON_THROW_ON_ERROR),
            null,
            $actor,
        ]);

        return $number;
    }

    /**
     * @param  list<mixed>  $params
     */
    private function assertRejected(PDO $pdo, string $sql, array $params, string $expectedState, ?string $messageContains = null): void
    {
        $pdo->exec('SAVEPOINT uji_tolak');

        try {
            $statement = $pdo->prepare($sql);
            $statement->execute($params);
            $pdo->exec('RELEASE SAVEPOINT uji_tolak');
            $this->fail("Query seharusnya ditolak: {$sql}");
        } catch (PDOException $exception) {
            $pdo->exec('ROLLBACK TO SAVEPOINT uji_tolak');
            $pdo->exec('RELEASE SAVEPOINT uji_tolak');

            $this->assertSame($expectedState, (string) $exception->getCode(), $exception->getMessage());

            if ($messageContains !== null) {
                $this->assertStringContainsString($messageContains, $exception->getMessage());
            }
        }
    }

    private function assertLaravelRejected(callable $callback, string $expectedState, string $messageContains): void
    {
        try {
            DB::transaction(static function () use ($callback): void {
                $callback();
            });
        } catch (QueryException $exception) {
            $this->assertSame($expectedState, (string) $exception->getCode(), $exception->getMessage());
            $this->assertStringContainsString($messageContains, $exception->getMessage());

            return;
        }

        $this->fail('Query seharusnya ditolak trigger PostgreSQL.');
    }

    private function rollback(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}
