<?php

namespace Tests\Acceptance;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Acceptance\Support\AcceptanceTestCase;

#[Group('acceptance')]
class DocumentLockAcceptanceTest extends AcceptanceTestCase
{
    public function test_update_langsung_invoice_terkirim_ditolak_dan_transisi_sah_lewat_fungsi_tercatat(): void
    {
        $this->freezeWib('2026-12-27 10:00:00');
        $admin = $this->admin();
        [$client, $contact] = $this->clientWithContact('Bu Contoh');
        $this->bindRenderer();

        $invoice = $this->createInvoiceDraft($admin, $client, $contact);
        $this->finalizeInvoice($invoice, $admin);

        $invoice->refresh();
        $this->assertSame('Terkirim', $invoice->status->value);
        $versionBefore = (int) $invoice->version;
        $itemId = (int) DB::table('document_items')->where('document_id', $invoice->id)->value('id');

        $this->assertDirectWriteRejected(
            fn () => DB::table('documents')->where('id', $invoice->id)->update(['subject' => 'Diubah langsung']),
        );
        $this->assertDirectWriteRejected(
            fn () => DB::table('documents')->where('id', $invoice->id)->update(['total' => 1]),
        );
        $this->assertDirectWriteRejected(
            fn () => DB::table('document_items')->where('id', $itemId)->update(['unit_price' => 1]),
        );

        $invoice->refresh();
        $this->assertSame('Terkirim', $invoice->status->value);
        $this->assertSame(575_000, $invoice->total);
        $this->assertSame('Servis komputer dan jaringan', $invoice->subject);
        $this->assertSame($versionBefore, (int) $invoice->version);

        DB::select(
            'SELECT public.fn_document_transition(?, ?, ?, ?)',
            [$invoice->id, 'Menunggu Cair', 'admin@contoh.test', 'Klien minta tempo pembayaran'],
        );

        $invoice->refresh();
        $this->assertSame('Menunggu Cair', $invoice->status->value);
        $this->assertSame($versionBefore + 1, (int) $invoice->version);

        $audit = DB::table('audit_logs')
            ->where('action', 'status_changed')
            ->where('entry_type', 'document')
            ->where('entry_id', $invoice->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', $audit->actor);
        $changes = json_decode((string) $audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Terkirim', $changes['from']);
        $this->assertSame('Menunggu Cair', $changes['to']);
        $this->assertSame('Klien minta tempo pembayaran', $changes['reason']);

        $grant = $this->adminDb()->table('document_edit_grants')
            ->where('document_id', $invoice->id)
            ->where('mode', 'transisi')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($grant);
        $this->assertSame('admin@contoh.test', $grant->actor);
        $this->assertSame('Klien minta tempo pembayaran', $grant->reason);
    }

    private function assertDirectWriteRejected(callable $callback): void
    {
        try {
            DB::transaction(static function () use ($callback): void {
                $callback();
            });
            $this->fail('Penulisan langsung dokumen Terkirim seharusnya ditolak DB.');
        } catch (QueryException $exception) {
            $this->assertSame('VD001', (string) $exception->getCode(), $exception->getMessage());
            $this->assertStringContainsString('DOCUMENT_LOCKED', $exception->getMessage());
        }
    }
}
