<?php

namespace Tests\Unit\Clients;

use App\Models\Client;
use App\Models\Contact;
use App\Models\ContactAlias;
use App\Services\Clients\AiClientRef;
use App\Services\Clients\ClientMatcher;
use App\Services\Clients\MatchContext;
use App\Services\Clients\MatchResult;
use App\Services\Clients\PhoneNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClientMatcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_alias_linked_to_two_clients_requires_choice_and_choice_returns_client_id(): void
    {
        $perorangan = $this->client('perorangan', 'Bu X');
        $instansi = $this->client('instansi', 'Toko X');
        $contact = $this->contact('Bu X', '0812-1111-2222');
        $this->link($contact, $perorangan);
        $this->link($contact, $instansi);
        ContactAlias::query()->create(['contact_id' => $contact->id, 'alias' => 'Bu X']);

        $result = (new ClientMatcher)->match(new AiClientRef(namaMentah: 'Bu X'));

        $this->assertSame(MatchResult::STATUS_PERLU_PILIHAN, $result->status);
        $this->assertNull($result->clientId);
        $this->assertSame(MatchResult::VIA_ALIAS, $result->via);
        $this->assertCount(2, $result->candidates);

        $candidateIds = array_column($result->candidates, 'clientId');
        $this->assertContains($perorangan->id, $candidateIds);
        $this->assertContains($instansi->id, $candidateIds);

        $chosen = $result->choose($instansi->id);
        $this->assertSame(MatchResult::STATUS_COCOK, $chosen->status);
        $this->assertSame($instansi->id, $chosen->clientId);
    }

    public function test_phone_formats_match_same_contact_and_instansi_phone_is_never_certain(): void
    {
        $instansi = $this->client('instansi', 'Instansi Fiktif');
        $contact = $this->contact('Kontak Fiktif', '0812-1111-2222');
        $this->link($contact, $instansi);

        $matcher = new ClientMatcher;

        foreach (['0812-1111-2222', '+62 812 1111 2222', '6281211112222'] as $phone) {
            $result = $matcher->match(new AiClientRef(phone: $phone));

            $this->assertSame(MatchResult::STATUS_PERLU_PILIHAN, $result->status, $phone);
            $this->assertSame(MatchResult::VIA_NOMOR, $result->via, $phone);
            $this->assertSame($contact->id, $result->contactId, $phone);
            $this->assertSame([$instansi->id], array_column($result->candidates, 'clientId'), $phone);
        }

        $this->assertTrue((new PhoneNormalizer)->equals('0812-1111-2222', '+62 812 1111 2222'));
        $this->assertNull((new PhoneNormalizer)->normalize('12345'));
    }

    public function test_phone_linked_only_to_perorangan_is_cocok(): void
    {
        $perorangan = $this->client('perorangan', 'Pak Fiktif');
        $contact = $this->contact('Pak Fiktif', '+62 813 2222 3333');
        $this->link($contact, $perorangan);

        $result = (new ClientMatcher)->match(new AiClientRef(phone: '0813-2222-3333'));

        $this->assertSame(MatchResult::STATUS_COCOK, $result->status);
        $this->assertSame($perorangan->id, $result->clientId);
        $this->assertSame($contact->id, $result->contactId);
    }

    public function test_unknown_name_does_not_create_a_client(): void
    {
        $this->client('perorangan', 'Klien Ada');
        $before = Client::query()->count();

        $result = (new ClientMatcher)->match(new AiClientRef(namaMentah: 'Nama Tak Dikenal'));

        $this->assertSame(MatchResult::STATUS_TIDAK_DIKENAL, $result->status);
        $this->assertNull($result->clientId);
        $this->assertSame([], $result->candidates);
        $this->assertSame($before, Client::query()->count());
    }

    public function test_merged_client_resolves_to_primary_and_archived_is_excluded(): void
    {
        $primary = $this->client('perorangan', 'Bu Utama');
        $merged = $this->client('perorangan', 'Bu Lama', ['merged_into_id' => $primary->id]);
        $archived = $this->client('perorangan', 'Bu Arsip', ['archived_at' => now('UTC')]);

        $matcher = new ClientMatcher;

        $result = $matcher->match(new AiClientRef(namaMentah: 'Bu Lama'));
        $this->assertSame(MatchResult::STATUS_COCOK, $result->status);
        $this->assertSame($primary->id, $result->clientId);
        $this->assertSame(MatchResult::VIA_NAMA_KLIEN, $result->via);

        $archivedResult = $matcher->match(new AiClientRef(namaMentah: 'Bu Arsip'));
        $this->assertSame(MatchResult::STATUS_TIDAK_DIKENAL, $archivedResult->status);
        $this->assertSame($primary->id, $merged->merged_into_id);
        $this->assertNotNull($archived->archived_at);
    }

    public function test_exact_client_name_is_matched_case_insensitively_with_edge_punctuation_trimmed(): void
    {
        $client = $this->client('perorangan', 'Bu Fiktif');

        $result = (new ClientMatcher)->match(new AiClientRef(namaMentah: '  "bu fiktif," '));

        $this->assertSame(MatchResult::STATUS_COCOK, $result->status);
        $this->assertSame($client->id, $result->clientId);
        $this->assertSame(MatchResult::VIA_NAMA_KLIEN, $result->via);
    }

    public function test_placeholder_from_mask_is_restored_and_follows_name_rules(): void
    {
        $client = $this->client('perorangan', 'Bu Fiktif');

        $result = (new ClientMatcher)->match(
            new AiClientRef(placeholder: 'KLIEN-DIKENAL-1'),
            new MatchContext(placeholderNames: ['KLIEN-DIKENAL-1' => 'Bu Fiktif']),
        );

        $this->assertSame(MatchResult::STATUS_COCOK, $result->status);
        $this->assertSame($client->id, $result->clientId);
        $this->assertSame(MatchResult::VIA_PLACEHOLDER, $result->via);
    }

    public function test_contact_linked_to_instansi_and_perorangan_requires_choice_even_after_merge(): void
    {
        $instansi = $this->client('instansi', 'Toko Fiktif');
        $mergedPerorangan = $this->client('perorangan', 'Bu Fiktif', ['merged_into_id' => $instansi->id]);
        $contact = $this->contact('Kontak Fiktif', '0812-9999-8888');
        $this->link($contact, $instansi);
        $this->link($contact, $mergedPerorangan);
        ContactAlias::query()->create(['contact_id' => $contact->id, 'alias' => 'Bu Fiktif']);

        $result = (new ClientMatcher)->match(new AiClientRef(namaMentah: 'Bu Fiktif'));

        $this->assertSame(MatchResult::STATUS_PERLU_PILIHAN, $result->status);
        $this->assertSame([$instansi->id], array_column($result->candidates, 'clientId'));
    }

    public function test_same_alias_on_two_contacts_collects_all_candidates(): void
    {
        $first = $this->client('perorangan', 'Klien Satu');
        $second = $this->client('perorangan', 'Klien Dua');
        $contactA = $this->contact('Kontak A', null);
        $contactB = $this->contact('Kontak B', null);
        $this->link($contactA, $first);
        $this->link($contactB, $second);
        ContactAlias::query()->create(['contact_id' => $contactA->id, 'alias' => 'Bu Kembar']);
        ContactAlias::query()->create(['contact_id' => $contactB->id, 'alias' => 'Bu Kembar']);

        $result = (new ClientMatcher)->match(new AiClientRef(namaMentah: 'Bu Kembar'));

        $this->assertSame(MatchResult::STATUS_PERLU_PILIHAN, $result->status);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column($result->candidates, 'clientId'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function client(string $type, string $name, array $overrides = []): Client
    {
        return Client::query()->create(array_merge([
            'type' => $type,
            'name' => $name,
            'default_due_days' => 7,
            'merged_into_id' => null,
            'archived_at' => null,
        ], $overrides));
    }

    private function contact(string $name, ?string $phone): Contact
    {
        return Contact::query()->create([
            'name' => $name,
            'phone' => $phone,
        ]);
    }

    private function link(Contact $contact, Client $client): void
    {
        DB::table('client_contact')->insert([
            'client_id' => $client->id,
            'contact_id' => $contact->id,
        ]);
    }
}
