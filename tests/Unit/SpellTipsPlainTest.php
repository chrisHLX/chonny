<?php

namespace Tests\Unit;

use App\Support\CardTips;
use App\Support\SpellTips;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What an ability's tooltip says when the data has a hole in it, and how a page comes to carry its tooltips (2027-01-02). */
class SpellTipsPlainTest extends TestCase
{
    public static function texts(): array
    {
        return [
            'a length gets its unit' => ['Stuns the target for 4. Lasts 8.', 'Stuns the target for 4 sec. Lasts 8 sec.'],
            'an amount does not' => ['Healing an ally for 1.6.', 'Healing an ally for 1.6.'],
            'already right' => ['Stuns the target for 4 sec.', 'Stuns the target for 4 sec.'],
            'an unknown amount goes' => ['Strikes for (varies) Physical damage.', 'Strikes for Physical damage.'],
            'a later sentence with a formula goes' => ['Stuns the target for 4 sec. Deals ${$s1*2} more.', 'Stuns the target for 4 sec.'],
            'nothing true left' => ['Deals $s1 damage.', null],
            'empty' => ['', null],
        ];
    }

    #[DataProvider('texts')]
    public function test_plain(string $in, ?string $out): void
    {
        $this->assertSame($out, SpellTips::plain($in));
    }

    public function test_a_page_carries_each_tip_once_and_safely(): void
    {
        $this->mock(SpellTips::class)->shouldReceive('for')->andReturnUsing(fn ($n) => match ($n) {
            'Garrote' => ['text' => 'Silences </script> & more.', 'facts' => '6s cooldown'], default => null,
        });
        $html = CardTips::into('<body><i data-sp="Garrote - Silence"></i><i data-sp="Garrote - Silence"></i><i data-sp="Unknown"></i></body>');
        $this->assertSame(1, substr_count($html, 'Silences'));
        $this->assertSame(1, substr_count($html, '</script>'), 'a description cannot close the script');
        $this->assertStringNotContainsString('"Unknown"', explode('mcTips', $html)[1]);
        $this->assertSame('<body>none</body>', CardTips::into('<body>none</body>'));
    }
}
