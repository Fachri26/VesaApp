<?php

namespace App\Services\Business;

use App\Models\BusinessProfile;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BusinessProfileService
{
    public const DEFAULT_NAME = 'VesaComputer';

    public const DEFAULT_ADDRESS = 'Jl. Matrial No.9, RT.4/RW.1, Srengseng Sawah, Kec. Jagakarsa, Kota Jakarta Selatan, Daerah Khusus Ibukota Jakarta 12640';

    /**
     * @var array<string, string>
     */
    private const TEXT_FIELDS = [
        'name' => 'name',
        'address' => 'address',
        'phone' => 'phone',
        'email' => 'email',
        'bank_account' => 'bank_account',
        'default_payment_terms' => 'default_payment_terms',
        'default_warranty' => 'default_warranty',
        'default_notes' => 'default_notes',
    ];

    public function __construct(
        private readonly AssetStore $assets,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'id' => 1,
            'name' => self::DEFAULT_NAME,
            'address' => self::DEFAULT_ADDRESS,
            'phone' => null,
            'email' => null,
            'bank_account' => null,
            'logo_path' => null,
            'stamp_path' => null,
            'signature_path' => null,
            'default_payment_terms' => null,
            'default_warranty' => null,
            'default_notes' => null,
        ];
    }

    public function profile(): BusinessProfile
    {
        return BusinessProfile::query()->firstOrCreate(
            ['id' => 1],
            self::defaults(),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(array $data, string $actor): BusinessProfile
    {
        return DB::transaction(function () use ($data, $actor): BusinessProfile {
            $profile = BusinessProfile::query()->lockForUpdate()->find(1);

            if ($profile === null) {
                $profile = BusinessProfile::query()->create(self::defaults());
                $profile = BusinessProfile::query()->lockForUpdate()->findOrFail(1);
            }

            $changes = [];

            foreach (self::TEXT_FIELDS as $input => $column) {
                if (! array_key_exists($input, $data)) {
                    continue;
                }

                $value = $data[$input];
                $value = is_string($value) ? trim($value) : $value;
                $value = $value === '' ? null : $value;
                $previous = $profile->getAttribute($column);

                if ($previous === $value) {
                    continue;
                }

                $profile->setAttribute($column, $value);
                $changes[$column] = [
                    'from' => $previous,
                    'to' => $value,
                ];
            }

            if ($changes === []) {
                return $profile;
            }

            $profile->updated_at = now('UTC');
            $profile->save();

            $this->audit->log(
                $actor,
                'business_profile_updated',
                $changes,
                'business_profile',
                1,
            );

            return $profile;
        });
    }

    public function updateAsset(string $asset, UploadedFile $file, string $actor): BusinessProfile
    {
        $field = AssetStore::pathField($asset);

        return DB::transaction(function () use ($asset, $field, $file, $actor): BusinessProfile {
            $profile = $this->profile();
            $profile = BusinessProfile::query()->lockForUpdate()->findOrFail(1);
            $previous = $profile->getAttribute($field);

            $path = $this->assets->store($asset, $file);

            if ($previous === $path) {
                return $profile;
            }

            $profile->setAttribute($field, $path);
            $profile->updated_at = now('UTC');
            $profile->save();

            $this->audit->log(
                $actor,
                'business_asset_updated',
                [
                    $field => [
                        'from' => $previous,
                        'to' => $path,
                    ],
                ],
                'business_profile',
                1,
            );

            return $profile;
        });
    }

    public function deleteAsset(string $asset, string $actor): BusinessProfile
    {
        $field = AssetStore::pathField($asset);

        return DB::transaction(function () use ($asset, $field, $actor): BusinessProfile {
            $profile = BusinessProfile::query()->lockForUpdate()->find(1);

            if ($profile === null) {
                $profile = $this->profile();
                $profile = BusinessProfile::query()->lockForUpdate()->findOrFail(1);
            }

            $previous = $profile->getAttribute($field);

            if ($previous === null) {
                return $profile;
            }

            if ($this->isReferenced((string) $previous)) {
                throw ValidationException::withMessages([
                    $asset => 'Aset masih dirujuk oleh dokumen/snapshot dan tidak dapat dihapus.',
                ]);
            }

            $profile->setAttribute($field, null);
            $profile->updated_at = now('UTC');
            $profile->save();

            $this->assets->delete((string) $previous);

            $this->audit->log(
                $actor,
                'business_asset_deleted',
                [
                    $field => [
                        'from' => $previous,
                        'to' => null,
                    ],
                ],
                'business_profile',
                1,
            );

            return $profile;
        });
    }

    public function isReferenced(string $path): bool
    {
        $rows = DB::table('document_snapshots')->select('data')->get();

        foreach ($rows as $row) {
            $data = $row->data;

            if (is_string($data)) {
                try {
                    $data = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    continue;
                }
            }

            if ($this->containsString($data, $path)) {
                return true;
            }
        }

        return false;
    }

    private function containsString(mixed $value, string $needle): bool
    {
        if (is_string($value)) {
            return $value === $needle;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->containsString($item, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }
}
