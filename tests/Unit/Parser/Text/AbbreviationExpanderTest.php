<?php

namespace Tests\Unit\Parser\Text;

use App\Services\Parser\Text\AbbreviationExpander;
use Tests\TestCase;

class AbbreviationExpanderTest extends TestCase
{
    public function test_expands_dictionary_words_and_keeps_nominal_units(): void
    {
        $result = (new AbbreviationExpander)->expand('blm sdh dg yg utk tgl, beli ram 250rb 2k');

        $this->assertSame('belum sudah dengan yang untuk tanggal, beli ram 250rb 2k', $result['text']);
        $this->assertSame([], $result['ambiguities']);
    }

    public function test_single_letter_abbreviations_are_flagged_ambiguous(): void
    {
        $result = (new AbbreviationExpander)->expand('d rumah k Bu Fiktif');

        $this->assertSame('di rumah ke Bu Fiktif', $result['text']);
        $this->assertSame(['singkatan_ambigu:d', 'singkatan_ambigu:k'], $result['ambiguities']);
    }

    public function test_does_not_touch_words_that_merely_contain_an_abbreviation(): void
    {
        $result = (new AbbreviationExpander)->expand('digadang untuk dagang');

        $this->assertSame('digadang untuk dagang', $result['text']);
        $this->assertSame([], $result['ambiguities']);
    }
}
