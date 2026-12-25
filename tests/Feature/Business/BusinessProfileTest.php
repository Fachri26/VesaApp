<?php

namespace Tests\Feature\Business;

use App\Models\BusinessProfile;
use App\Models\Document;
use App\Models\User;
use App\Services\Business\BusinessProfileService;
use Database\Seeders\BusinessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class BusinessProfileTest extends TestCase
{
    use RefreshDatabase;

    private const PNG_A = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private const PNG_B = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        $this->seed(BusinessProfileSeeder::class);
        $this->withoutVite();
    }

    public function test_seeder_mengisi_default_nama_dan_alamat(): void
    {
        $profile = BusinessProfile::query()->findOrFail(1);

        $this->assertSame('VesaComputer', $profile->name);
        $this->assertSame(BusinessProfileService::DEFAULT_ADDRESS, $profile->address);
        $this->assertSame(
            'Jl. Matrial No.9, RT.4/RW.1, Srengseng Sawah, Kec. Jagakarsa, Kota Jakarta Selatan, Daerah Khusus Ibukota Jakarta 12640',
            $profile->address,
        );
    }

    public function test_admin_menyimpan_profil_dengan_audit_lama_dan_baru(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put('/pengaturan/profil', [
                'name' => 'VesaComputer Baru',
                'address' => BusinessProfileService::DEFAULT_ADDRESS,
                'phone' => '021-123456',
                'email' => 'usaha@contoh.test',
                'bank_account' => "Bank Contoh\n1234567890\nVesaComputer",
                'default_payment_terms' => 'Pelunasan setelah pekerjaan selesai.',
                'default_warranty' => 'Garansi 7 hari.',
                'default_notes' => 'Software tidak termasuk garansi.',
            ])
            ->assertRedirect(route('settings.index').'#profil');

        $profile = BusinessProfile::query()->findOrFail(1);
        $this->assertSame('VesaComputer Baru', $profile->name);
        $this->assertSame('021-123456', $profile->phone);
        $this->assertSame('usaha@contoh.test', $profile->email);

        $audits = DB::table('audit_logs')->where('action', 'business_profile_updated')->get();
        $this->assertCount(1, $audits);

        $audit = $audits->first();
        $this->assertSame('admin@contoh.test', $audit->actor);
        $this->assertSame('business_profile', $audit->entry_type);
        $this->assertSame(1, (int) $audit->entry_id);
        $changes = json_decode($audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('VesaComputer', $changes['name']['from']);
        $this->assertSame('VesaComputer Baru', $changes['name']['to']);
        $this->assertNull($changes['phone']['from']);
        $this->assertSame('021-123456', $changes['phone']['to']);
        $this->assertArrayNotHasKey('address', $changes);
        $this->assertArrayNotHasKey('logo_path', $changes);

        $this->actingAs($admin)
            ->put('/pengaturan/profil', [
                'name' => 'VesaComputer Baru',
                'address' => BusinessProfileService::DEFAULT_ADDRESS,
                'phone' => '021-123456',
                'email' => 'usaha@contoh.test',
                'bank_account' => "Bank Contoh\n1234567890\nVesaComputer",
                'default_payment_terms' => 'Pelunasan setelah pekerjaan selesai.',
                'default_warranty' => 'Garansi 7 hari.',
                'default_notes' => 'Software tidak termasuk garansi.',
            ])
            ->assertRedirect(route('settings.index').'#profil');

        $this->assertSame(1, DB::table('audit_logs')->where('action', 'business_profile_updated')->count());

        $this->actingAs($admin)
            ->put('/pengaturan/profil', [
                'name' => '',
                'address' => 'Alamat',
                'email' => 'bukan-email',
            ])
            ->assertSessionHasErrors(['name', 'email']);
    }

    public function test_logo_png_valid_tersimpan_di_disk_privat_dan_berkas_tidak_publik(): void
    {
        $admin = $this->admin();
        $file = UploadedFile::fake()->createWithContent('logo.png', base64_decode(self::PNG_A));

        $this->actingAs($admin)
            ->post('/pengaturan/profil/aset/logo', ['file' => $file])
            ->assertRedirect(route('settings.index').'#profil');

        $profile = BusinessProfile::query()->findOrFail(1);
        $path = $profile->logo_path;

        $this->assertNotNull($path);
        $this->assertMatchesRegularExpression('#^business-assets/[0-9a-f]{64}\.png$#', $path);
        $this->assertStringNotContainsString('logo', basename($path));
        Storage::disk('private')->assertExists($path);
        $this->assertSame(base64_decode(self::PNG_A), Storage::disk('private')->get($path));

        $audit = DB::table('audit_logs')->where('action', 'business_asset_updated')->first();
        $this->assertNotNull($audit);
        $this->assertSame('admin@contoh.test', $audit->actor);
        $changes = json_decode($audit->changes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($changes['logo_path']['from']);
        $this->assertSame($path, $changes['logo_path']['to']);
        $this->assertStringNotContainsString(base64_encode(base64_decode(self::PNG_A)), (string) $audit->changes);

        $this->get('/storage/'.$path)->assertNotFound();

        $signed = URL::temporarySignedRoute('business.assets.show', now()->addMinutes(5), ['asset' => 'logo']);

        auth()->logout();
        $this->get($signed)->assertRedirect(route('login'));

        $this->actingAs($this->developer())->get($signed)->assertForbidden();

        $response = $this->actingAs($admin)->get($signed);
        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame(base64_decode(self::PNG_A), $response->getContent());

        $this->actingAs($admin)
            ->get(route('business.assets.show', ['asset' => 'logo']))
            ->assertForbidden();
    }

    public function test_svg_dan_berkas_lebih_dari_satu_mb_ditolak(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post('/pengaturan/profil/aset/logo', [
                'file' => UploadedFile::fake()->createWithContent(
                    'logo.svg',
                    '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><rect width="1" height="1"/></svg>',
                ),
            ])
            ->assertSessionHasErrors('logo');

        $this->actingAs($admin)
            ->post('/pengaturan/profil/aset/logo', [
                'file' => UploadedFile::fake()->create('besar.png', 1025, 'image/png'),
            ])
            ->assertSessionHasErrors('logo');

        $this->actingAs($admin)
            ->post('/pengaturan/profil/aset/stempel', [
                'file' => UploadedFile::fake()->createWithContent('stempel.png', base64_decode(self::PNG_A)),
            ])
            ->assertNotFound();

        $this->actingAs($admin)
            ->post('/pengaturan/profil/aset/stamp', [
                'file' => UploadedFile::fake()->createWithContent('stamp.svg', '<svg></svg>'),
            ])
            ->assertSessionHasErrors('stamp');

        $this->actingAs($admin)
            ->post('/pengaturan/profil/aset/logo', [])
            ->assertSessionHasErrors('logo');

        $profile = BusinessProfile::query()->findOrFail(1);
        $this->assertNull($profile->logo_path);
        $this->assertNull($profile->stamp_path);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'business_asset_updated')->count());
    }

    public function test_mengganti_logo_menulis_berkas_baru_dan_berkas_lama_tetap_ada(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post('/pengaturan/profil/aset/logo', [
                'file' => UploadedFile::fake()->createWithContent('logo.png', base64_decode(self::PNG_A)),
            ])
            ->assertRedirect(route('settings.index').'#profil');

        $firstPath = BusinessProfile::query()->findOrFail(1)->logo_path;

        $this->actingAs($admin)
            ->post('/pengaturan/profil/aset/logo', [
                'file' => UploadedFile::fake()->createWithContent('logo-baru.png', base64_decode(self::PNG_B)),
            ])
            ->assertRedirect(route('settings.index').'#profil');

        $secondPath = BusinessProfile::query()->findOrFail(1)->logo_path;

        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('private')->assertExists($firstPath);
        Storage::disk('private')->assertExists($secondPath);

        $document = Document::factory()->create();
        DB::statement("SELECT public.fn_document_add_grant(?, 'finalisasi', 'uji', 'fixture', NULL)", [$document->id]);
        DB::table('document_snapshots')->insert([
            'document_id' => $document->id,
            'version' => 1,
            'data' => json_encode([
                'business' => [
                    'logo_path' => $secondPath,
                ],
            ], JSON_THROW_ON_ERROR),
            'pdf_path' => null,
            'created_at' => now('UTC'),
        ]);

        $this->actingAs($admin)
            ->delete('/pengaturan/profil/aset/logo')
            ->assertSessionHasErrors('logo');

        Storage::disk('private')->assertExists($secondPath);
        $this->assertSame($secondPath, BusinessProfile::query()->findOrFail(1)->logo_path);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'business_asset_deleted')->count());

        $this->actingAs($admin)
            ->post('/pengaturan/profil/aset/stamp', [
                'file' => UploadedFile::fake()->createWithContent('stamp.png', base64_decode(self::PNG_A)),
            ])
            ->assertRedirect(route('settings.index').'#profil');

        $stampPath = BusinessProfile::query()->findOrFail(1)->stamp_path;
        $this->assertNotNull($stampPath);

        $this->actingAs($admin)
            ->delete('/pengaturan/profil/aset/stamp')
            ->assertRedirect(route('settings.index').'#profil');

        $this->assertNull(BusinessProfile::query()->findOrFail(1)->stamp_path);
        Storage::disk('private')->assertMissing($stampPath);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'business_asset_deleted')->count());
    }

    public function test_props_pengaturan_memuat_profil_tanpa_path_privat_dan_url_bertanda_tangan(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post('/pengaturan/profil/aset/logo', [
                'file' => UploadedFile::fake()->createWithContent('logo.png', base64_decode(self::PNG_A)),
            ]);

        $path = BusinessProfile::query()->findOrFail(1)->logo_path;

        $this->actingAs($admin)
            ->get('/pengaturan')
            ->assertOk()
            ->assertInertia(function ($page) use ($path) {
                $page->component('Settings/Index');
                $props = $page->toArray()['props'];
                $profile = $props['profile'];

                $this->assertSame('VesaComputer', $profile['name']);
                $this->assertSame(BusinessProfileService::DEFAULT_ADDRESS, $profile['address']);
                $this->assertNull($profile['stamp_url']);
                $this->assertNotNull($profile['logo_url']);
                $this->assertStringContainsString('signature=', $profile['logo_url']);
                $this->assertStringContainsString('/pengaturan/profil/aset/logo', $profile['logo_url']);
                $this->assertArrayNotHasKey('logo_path', $profile);
                $this->assertStringNotContainsString($path, json_encode($profile, JSON_THROW_ON_ERROR));
            });
    }

    public function test_non_admin_dan_tamu_ditolak(): void
    {
        $developer = $this->developer();

        $this->actingAs($developer)->get('/pengaturan/profil')->assertForbidden();
        $this->actingAs($developer)
            ->put('/pengaturan/profil', ['name' => 'X', 'address' => 'Y'])
            ->assertForbidden();
        $this->actingAs($developer)
            ->post('/pengaturan/profil/aset/logo', [
                'file' => UploadedFile::fake()->createWithContent('logo.png', base64_decode(self::PNG_A)),
            ])
            ->assertForbidden();
        $this->actingAs($developer)
            ->delete('/pengaturan/profil/aset/logo')
            ->assertForbidden();

        $signed = URL::temporarySignedRoute('business.assets.show', now()->addMinutes(5), ['asset' => 'logo']);
        $this->actingAs($developer)->get($signed)->assertForbidden();

        auth()->logout();

        $this->get('/pengaturan/profil')->assertRedirect(route('login'));
        $this->put('/pengaturan/profil', [])->assertRedirect(route('login'));
        $this->post('/pengaturan/profil/aset/logo', [])->assertRedirect(route('login'));
        $this->delete('/pengaturan/profil/aset/logo')->assertRedirect(route('login'));
    }

    private function admin(): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin@contoh.test',
            'role' => 'admin',
        ]);
    }

    private function developer(): User
    {
        return User::query()->create([
            'name' => 'Developer Uji',
            'email' => 'developer@contoh.test',
            'role' => 'developer',
        ]);
    }
}
