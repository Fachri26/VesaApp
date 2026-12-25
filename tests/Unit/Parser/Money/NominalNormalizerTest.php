<?php

namespace Tests\Unit\Parser\Money;

use App\Services\Parser\Money\NominalNormalizer;
use App\Services\Parser\Money\NominalPolicy;
use App\Services\Settings\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NominalNormalizerTest extends TestCase
{
    use RefreshDatabase;

    public function test_multiplier_units_and_separators_are_normalized_to_integer_rupiah(): void
    {
        $normalizer = $this->normalizer();

        $cases = [
            '250rb' => 250_000,
            '250 rb' => 250_000,
            '250RB' => 250_000,
            '250ribu' => 250_000,
            '250k' => 250_000,
            '1,5jt' => 1_500_000,
            '1,5 jt' => 1_500_000,
            '2 juta' => 2_000_000,
            '1.500.000' => 1_500_000,
            'Rp 250.000' => 250_000,
            '250.000,00' => 250_000,
            '250rb-an' => 250_000,
            '1,55rb' => 1_550,
            '0,5rb' => 500,
        ];

        foreach ($cases as $text => $expected) {
            $result = $normalizer->normalize($text);

            $this->assertFalse($result->ambiguous, "Input {$text} seharusnya tidak ambigu.");
            $this->assertSame($expected, $result->amount, "Input {$text}");
            $this->assertIsInt($result->amount);
        }
    }

    public function test_ambiguous_inputs_have_null_amount_and_need_confirmation(): void
    {
        $normalizer = $this->normalizer();

        foreach (['1.5', '1,5', '', 'banyak', '-5rb', '0rb', '0', '1,5555rb', '250.000,50', '999999999999999999999rb', '1.5jt'] as $text) {
            $result = $normalizer->normalize($text);

            $this->assertTrue($result->ambiguous, "Input {$text} seharusnya ambigu.");
            $this->assertNull($result->amount, "Input {$text}");
            $this->assertTrue($result->needsConfirmation, "Input {$text}");
            $this->assertNotSame([], $result->reasons, "Input {$text}");
        }
    }

    public function test_plain_number_without_unit_needs_confirmation_with_tanpa_satuan(): void
    {
        $result = $this->normalizer()->normalize('250');

        $this->assertSame(250, $result->amount);
        $this->assertFalse($result->ambiguous);
        $this->assertTrue($result->needsConfirmation);
        $this->assertContains('tanpa_satuan', $result->reasons);
    }

    public function test_threshold_boundaries(): void
    {
        $normalizer = $this->normalizer();

        $below = $normalizer->normalize('99.999');
        $this->assertTrue($below->needsConfirmation);
        $this->assertSame(['di_bawah_ambang'], $below->reasons);

        $lowerBoundary = $normalizer->normalize('100.000');
        $this->assertFalse($lowerBoundary->needsConfirmation);
        $this->assertSame([], $lowerBoundary->reasons);

        $upperBoundary = $normalizer->normalize('1.000.000');
        $this->assertFalse($upperBoundary->needsConfirmation);
        $this->assertSame([], $upperBoundary->reasons);

        $above = $normalizer->normalize('1.000.001');
        $this->assertTrue($above->needsConfirmation);
        $this->assertSame(['di_atas_ambang'], $above->reasons);
    }

    public function test_thresholds_are_read_from_settings_on_each_call(): void
    {
        Settings::set('nominal.confirm_below', 300_000, 'test');
        Settings::set('nominal.confirm_above', 2_000_000, 'test');

        $normalizer = new NominalNormalizer;
        $first = $normalizer->normalize('250rb');
        $this->assertSame(250_000, $first->amount);
        $this->assertSame(['di_bawah_ambang'], $first->reasons);

        Settings::set('nominal.confirm_below', 200_000, 'test');

        $second = $normalizer->normalize('250rb');
        $this->assertSame(250_000, $second->amount);
        $this->assertSame([], $second->reasons);
        $this->assertFalse($second->needsConfirmation);
    }

    public function test_with_reason_combines_caller_reasons(): void
    {
        $result = $this->normalizer()->normalize('250rb')->withReason('klien_tidak_dikenal');

        $this->assertTrue($result->needsConfirmation);
        $this->assertSame(['klien_tidak_dikenal'], $result->reasons);
        $this->assertSame(250_000, $result->amount);
    }

    public function test_amount_is_never_a_float_for_a_broad_set_of_inputs(): void
    {
        $normalizer = $this->normalizer();
        $inputs = [
            '250rb', '1,5jt', '1.500.000', '2 juta', '1.5', '250', '0', '-1', 'Rp 1.000.000',
            '999.999.999.999', '9.999.999.999.999.999.999', '1,234567jt', '1,2,3rb', '..', '1..000',
        ];

        foreach ($inputs as $input) {
            $amount = $normalizer->normalize($input)->amount;
            $this->assertTrue($amount === null || is_int($amount), "Input {$input}");
        }
    }

    private function normalizer(): NominalNormalizer
    {
        return new NominalNormalizer(new NominalPolicy(100_000, 1_000_000));
    }
}
