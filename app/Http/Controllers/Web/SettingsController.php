<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateBotSettingsRequest;
use App\Http\Requests\Settings\UpdateConflictSettingsRequest;
use App\Http\Requests\Settings\UpdateParserSettingsRequest;
use App\Http\Requests\Settings\UpdateReminderSettingsRequest;
use App\Http\Requests\Settings\UpdateThresholdSettingsRequest;
use App\Models\Setting;
use App\Models\TelegramUser;
use App\Services\Audit\AuditLogger;
use App\Services\Business\BusinessProfileService;
use App\Services\Export\DataExportService;
use App\Services\Settings\SettingsRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class SettingsController extends Controller
{
    /**
     * Metadata tampilan opsi bentrok. Hanya K1-K9 yang dapat diatur;
     * K10 dan K12 adalah aturan tetap.
     *
     * @var array<string, array{label: string, options: array<string, string>}>
     */
    private const CONFLICT_META = [
        'K1' => [
            'label' => 'Percakapan baru mirip entri yang sudah ada',
            'options' => [
                'A' => 'Tanya dengan tombol (Ubah jadwal lama / Tambah jadwal baru / Abaikan)',
                'B' => 'Ubah otomatis dan beri tahu, dengan tombol untuk membatalkan',
                'C' => 'Simpan sebagai Menunggu konfirmasi dan serahkan ke admin',
            ],
        ],
        'K2' => [
            'label' => 'Proses ulang bertemu entri yang sudah diedit manual admin',
            'options' => [
                'A' => 'Tampilkan perbandingan sebelum dan sesudah, tunggu keputusan admin',
                'B' => 'Pertahankan hasil manual dan buang hasil baru',
                'C' => 'Terapkan hasil baru dan timpa dengan audit',
                'D' => 'Gabung per kolom: kolom manual dipertahankan, kolom lain diperbarui',
            ],
        ],
        'K3' => [
            'label' => 'Edit serentak dari web dan Telegram pada entri yang sama',
            'options' => [
                'A' => 'Tolak perubahan dari versi lama dan tampilkan data terbaru',
                'B' => 'Gabung per kolom bila kolom yang diubah berbeda, tolak bila sama',
                'C' => 'Yang terakhir menang dengan audit',
            ],
        ],
        'K4' => [
            'label' => 'Dua jadwal dengan waktu bertabrakan',
            'options' => [
                'A' => 'Simpan keduanya dan tampilkan peringatan di web dan balasan bot',
                'B' => 'Tanya teknisi mana yang dipertahankan atau diubah',
                'C' => 'Tolak entri kedua sampai dikonfirmasi',
            ],
        ],
        'K5' => [
            'label' => 'Nama klien bentrok atau klien duplikat',
            'options' => [
                'A' => 'Tanya dengan tombol (maksimal 3 pilihan ditambah Lainnya)',
                'B' => 'Pilih yang paling baru dipakai dan tandai ragu',
                'C' => 'Simpan tanpa klien dan serahkan ke Perlu ditinjau',
            ],
        ],
        'K6' => [
            'label' => 'Pengeluaran mirip',
            'options' => [
                'A' => 'Tanya "Ganda? Simpan lagi / Abaikan"',
                'B' => 'Simpan dengan penanda kemungkinan ganda untuk ditinjau admin',
                'C' => 'Tolak otomatis',
            ],
        ],
        'K7' => [
            'label' => 'Percakapan yang sama ditempel dua kali',
            'options' => [
                'A' => 'Abaikan dan beri tahu "Sudah tercatat"',
                'B' => 'Proses ulang sebagai versi baru dari entri lama',
                'C' => 'Tanya teknisi',
            ],
        ],
        'K8' => [
            'label' => 'Pembayaran melebihi sisa tagihan',
            'options' => [
                'A' => 'Tolak dengan pesan jelas dan tawarkan catat sebagai kelebihan bayar',
                'B' => 'Terima sebagai kelebihan bayar (kredit klien) yang ditandai',
                'C' => 'Simpan sementara dan serahkan ke Perlu ditinjau',
            ],
        ],
        'K9' => [
            'label' => 'Pembayaran mirip',
            'options' => [
                'A' => 'Minta konfirmasi admin',
                'B' => 'Simpan dengan penanda untuk ditinjau',
                'C' => 'Tolak',
            ],
        ],
    ];

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly AuditLogger $audit,
        private readonly BusinessProfileService $profiles,
        private readonly DataExportService $exports,
    ) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', Setting::class);

        $values = $this->settings->all();

        $telegramUsers = TelegramUser::query()
            ->orderByDesc('started_at')
            ->orderBy('telegram_id')
            ->get()
            ->map(fn (TelegramUser $user): array => [
                'telegram_id' => (int) $user->telegram_id,
                'chat_name' => $user->chat_name,
                'started_at' => $user->started_at?->toIso8601String(),
                'revoked_at' => $user->revoked_at?->toIso8601String(),
                'status' => $user->revoked_at === null ? 'aktif' : 'dicabut',
            ])
            ->all();

        return Inertia::render('Settings/Index', [
            'values' => [
                'confirm_below' => (int) $values['nominal.confirm_below'],
                'confirm_above' => (int) $values['nominal.confirm_above'],
                'long_threshold' => (int) $values['message.long_threshold'],
                'max_questions' => (int) $values['bot.max_questions'],
                'expire_hours' => (int) $values['confirm.expire_hours'],
                'morning_time' => (string) $values['reminder.morning_time'],
                'morning_enabled' => (bool) $values['reminder.morning_enabled'],
                'morning_empty_message' => (bool) $values['reminder.morning_empty_message'],
                'catchup_window_hours' => (int) $values['reminder.catchup_window_hours'],
                'technician_names' => array_values((array) $values['parser.technician_names']),
            ],
            'conflicts' => $this->conflictSettings($values),
            'telegramUsers' => $telegramUsers,
            'botTokenConfigured' => filled(config('services.telegram.bot_token')),
            'warnings' => $this->warnings(),
            'profile' => $this->profileProps(),
            'exports' => $this->exports->listExports(),
            'exportEncryptionConfigured' => $this->exportEncryptionConfigured(),
        ]);
    }

    private function exportEncryptionConfigured(): bool
    {
        $mode = strtolower(trim((string) config('vesa.export.encryption', 'age')));

        return match ($mode) {
            'age' => filled(config('vesa.export.age_recipient')),
            'gpg' => filled(config('vesa.export.gpg_recipient')),
            default => false,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function profileProps(): array
    {
        $profile = $this->profiles->profile();

        $assetUrl = static function (string $asset) use ($profile): ?string {
            $field = match ($asset) {
                'logo' => 'logo_path',
                'stamp' => 'stamp_path',
                'signature' => 'signature_path',
            };

            if (! filled($profile->getAttribute($field))) {
                return null;
            }

            return URL::temporarySignedRoute(
                'business.assets.show',
                now()->addMinutes(10),
                ['asset' => $asset],
            );
        };

        return [
            'name' => (string) $profile->name,
            'address' => (string) ($profile->address ?? ''),
            'phone' => $profile->phone,
            'email' => $profile->email,
            'bank_account' => $profile->bank_account,
            'default_payment_terms' => $profile->default_payment_terms,
            'default_warranty' => $profile->default_warranty,
            'default_notes' => $profile->default_notes,
            'logo_url' => $assetUrl('logo'),
            'stamp_url' => $assetUrl('stamp'),
            'signature_url' => $assetUrl('signature'),
        ];
    }

    public function updateBot(UpdateBotSettingsRequest $request): RedirectResponse
    {
        Gate::authorize('update', Setting::class);

        $validated = $request->validated();
        $telegramId = (int) $validated['telegram_id'];
        $actor = (string) $request->user()->email;
        $action = (string) $validated['action'];

        if ($action === 'revoke') {
            DB::transaction(function () use ($telegramId, $actor): void {
                $user = TelegramUser::query()->lockForUpdate()->find($telegramId);

                if ($user === null) {
                    throw ValidationException::withMessages([
                        'telegram_id' => 'ID Telegram tidak ditemukan.',
                    ]);
                }

                if ($user->revoked_at !== null) {
                    return;
                }

                $user->revoked_at = now('UTC');
                $user->save();

                $this->audit->log(
                    $actor,
                    'telegram_user_revoked',
                    [
                        'telegram_id' => $telegramId,
                        'revoked_at' => $user->revoked_at->toIso8601String(),
                    ],
                    'telegram_user',
                    $telegramId,
                );
            });

            return redirect()
                ->route('settings.index')
                ->with('status', "Izin ID Telegram {$telegramId} dicabut.");
        }

        $chatName = $validated['chat_name'] ?? null;

        DB::transaction(function () use ($telegramId, $chatName, $actor): void {
            $user = TelegramUser::query()->lockForUpdate()->find($telegramId);

            if ($user !== null && $user->revoked_at === null) {
                throw ValidationException::withMessages([
                    'telegram_id' => 'ID Telegram sudah terdaftar dan aktif.',
                ]);
            }

            if ($user === null) {
                $user = TelegramUser::create([
                    'telegram_id' => $telegramId,
                    'chat_name' => $chatName,
                    'started_at' => null,
                    'revoked_at' => null,
                ]);

                $this->audit->log(
                    $actor,
                    'telegram_user_added',
                    [
                        'after' => [
                            'telegram_id' => $telegramId,
                            'chat_name' => $user->chat_name,
                        ],
                    ],
                    'telegram_user',
                    $telegramId,
                );

                return;
            }

            $before = [
                'chat_name' => $user->chat_name,
                'revoked_at' => $user->revoked_at?->toIso8601String(),
            ];

            $user->revoked_at = null;

            if ($chatName !== null) {
                $user->chat_name = $chatName;
            }

            $user->save();

            $this->audit->log(
                $actor,
                'telegram_user_reactivated',
                [
                    'before' => $before,
                    'after' => [
                        'telegram_id' => $telegramId,
                        'chat_name' => $user->chat_name,
                        'revoked_at' => null,
                    ],
                ],
                'telegram_user',
                $telegramId,
            );
        });

        return redirect()
            ->route('settings.index')
            ->with('status', "ID Telegram {$telegramId} ditambahkan.");
    }

    public function updateThresholds(UpdateThresholdSettingsRequest $request): RedirectResponse
    {
        Gate::authorize('update', Setting::class);

        $validated = $request->validated();

        try {
            $this->settings->setMany([
                'nominal.confirm_below' => (int) $validated['confirm_below'],
                'nominal.confirm_above' => (int) $validated['confirm_above'],
                'message.long_threshold' => (int) $validated['long_threshold'],
                'bot.max_questions' => (int) $validated['max_questions'],
                'confirm.expire_hours' => (int) $validated['expire_hours'],
            ], (string) $request->user()->email);
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withErrors(['confirm_below' => $exception->getMessage()])
                ->withInput();
        }

        return redirect()
            ->route('settings.index')
            ->with('status', 'Ambang konfirmasi disimpan.');
    }

    public function updateReminder(UpdateReminderSettingsRequest $request): RedirectResponse
    {
        Gate::authorize('update', Setting::class);

        $validated = $request->validated();

        try {
            $this->settings->setMany([
                'reminder.morning_time' => (string) $validated['morning_time'],
                'reminder.morning_enabled' => filter_var($validated['morning_enabled'], FILTER_VALIDATE_BOOL),
                'reminder.morning_empty_message' => filter_var($validated['morning_empty_message'], FILTER_VALIDATE_BOOL),
                'reminder.catchup_window_hours' => (int) $validated['catchup_window_hours'],
            ], (string) $request->user()->email);
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withErrors(['morning_time' => $exception->getMessage()])
                ->withInput();
        }

        return redirect()
            ->route('settings.index')
            ->with('status', 'Pengingat pagi disimpan.');
    }

    public function updateConflictOptions(UpdateConflictSettingsRequest $request): RedirectResponse
    {
        Gate::authorize('update', Setting::class);

        $validated = $request->validated();
        $values = [];

        foreach ((array) $validated['options'] as $kind => $option) {
            $values['conflict.'.strtoupper((string) $kind)] = (string) $option;
        }

        try {
            $this->settings->setMany($values, (string) $request->user()->email);
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withErrors(['options' => $exception->getMessage()])
                ->withInput();
        }

        return redirect()
            ->route('settings.index')
            ->with('status', 'Opsi penanganan bentrok disimpan.');
    }

    public function updateParser(UpdateParserSettingsRequest $request): RedirectResponse
    {
        Gate::authorize('update', Setting::class);

        $validated = $request->validated();

        try {
            $this->settings->setMany([
                'parser.technician_names' => array_values((array) $validated['technician_names']),
            ], (string) $request->user()->email);
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withErrors(['technician_names' => $exception->getMessage()])
                ->withInput();
        }

        return redirect()
            ->route('settings.index')
            ->with('status', 'Nama teknisi disimpan.');
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<array{key: string, label: string, options: array<string, string>, value: string, default: string}>
     */
    private function conflictSettings(array $values): array
    {
        $items = [];

        foreach (self::CONFLICT_META as $kind => $meta) {
            $definition = SettingsRepository::definitions()["conflict.{$kind}"];

            $items[] = [
                'key' => $kind,
                'label' => $meta['label'],
                'options' => $meta['options'],
                'value' => (string) $values["conflict.{$kind}"],
                'default' => (string) $definition['default'],
            ];
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private function warnings(): array
    {
        if (! app()->isProduction()) {
            return [];
        }

        $developerIds = array_values(array_filter(
            array_map(
                static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
                (array) config('services.telegram.developer_ids', []),
            ),
            static fn (int $id): bool => $id > 0,
        ));

        if ($developerIds === []) {
            return [];
        }

        $activeIds = TelegramUser::query()
            ->whereNull('revoked_at')
            ->whereIn('telegram_id', $developerIds)
            ->orderBy('telegram_id')
            ->pluck('telegram_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($activeIds === []) {
            return [];
        }

        return [
            'ID pengembang ('.implode(', ', $activeIds).') masih terdaftar aktif saat APP_ENV=production. '
            .'ID pengembang hanya untuk pengujian dan harus dicabut sebelum dipakai nyata.',
        ];
    }
}
