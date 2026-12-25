<?php

namespace Tests\Feature\Payments;

use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\User;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use Illuminate\Testing\TestResponse;

trait InteractsWithPayments
{
    protected function bindRenderer(): void
    {
        $this->app->instance(DocumentPdfRenderer::class, new class implements DocumentPdfRenderer
        {
            public function render(array $payload): string
            {
                return "%PDF-1.4\n% ".hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))."\n";
            }
        });
    }

    protected function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);
    }

    protected function developer(): User
    {
        return User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'developer@contoh.test',
            'role' => 'developer',
        ]);
    }

    /**
     * @return array{0: Client, 1: Contact}
     */
    protected function clientWithContact(string $name): array
    {
        $client = Client::factory()->create(['name' => $name]);
        $contact = Contact::factory()->create(['name' => 'Budi']);
        $client->contacts()->attach($contact);

        return [$client, $contact];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function invoicePayload(Client $client, Contact $contact, array $overrides = []): array
    {
        return array_merge([
            'type' => 'invoice',
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'schedule_id' => null,
            'subject' => 'Servis komputer dan jaringan',
            'job_location' => 'Jl. Melati 1',
            'issued_on' => '2026-12-10',
            'due_on' => '2026-12-17',
            'work_completed_on' => '2026-12-09',
            'valid_until' => null,
            'estimated_days' => null,
            'payment_terms' => null,
            'warranty' => null,
            'notes' => 'Bayar paling lambat 7 hari.',
            'discount' => '25000',
            'items' => [
                ['type' => 'jasa', 'description' => 'Servis laptop', 'qty' => '1', 'unit' => 'unit', 'unit_price' => '225000'],
                ['type' => 'sparepart', 'description' => 'RAM 8GB', 'qty' => '1', 'unit' => 'pcs', 'unit_price' => '350000'],
                ['type' => 'jasa', 'description' => 'Konsultasi', 'qty' => '1', 'unit' => 'paket', 'unit_price' => '25000'],
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function createInvoiceDraft(User $admin, Client $client, Contact $contact, array $overrides = []): Document
    {
        $this->actingAs($admin)->post('/dokumen', $this->invoicePayload($client, $contact, $overrides))->assertRedirect();

        return Document::query()->latest('id')->firstOrFail();
    }

    protected function finalizeInvoice(Document $document, User $admin): void
    {
        $this->actingAs($admin)
            ->post("/dokumen/{$document->id}/finalkan")
            ->assertRedirect("/dokumen/{$document->id}");

        $document->refresh();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function paymentPayload(array $overrides = []): array
    {
        return array_merge([
            'paid_on' => '2026-12-18',
            'amount' => '200000',
            'method' => 'transfer',
            'notes' => '',
            'as_overpayment' => false,
            'confirm_similar' => false,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function postPayment(User $admin, Document $invoice, array $overrides = []): TestResponse
    {
        return $this->actingAs($admin)->post(
            "/dokumen/{$invoice->id}/pembayaran",
            $this->paymentPayload($overrides),
        );
    }
}
