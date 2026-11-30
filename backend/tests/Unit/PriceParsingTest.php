<?php

namespace Tests\Unit;

use App\Services\Prices\DamReportParser;
use App\Services\Prices\DamTickerSource;
use App\Services\Prices\PriceIngestor;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PriceParsingTest extends TestCase
{
    public function test_ticker_rows_are_parsed_from_the_dam_home_page_marquee(): void
    {
        $html = '<marquee><span class="stockbox"><a href="#x">চাল (মোটা) - আমন</a>:&nbsp;৫২.০০ - ৫৫.০০ <span class="up">▲০.০০%</span></span>'
            .'<span class="stockbox"><a href="#y">পেঁয়াজ - দেশী</a>:&nbsp;৬০.০০ - ৬৪.০০ <span>▲০.০০%</span></span>'
            .'<span class="stockbox"><a href="#z">কাঁচা মরিচ</a>: 218.00 - 237.00</span></marquee>';

        $rows = (new DamTickerSource)->parse($html, Carbon::parse('2026-11-30'));

        $this->assertCount(3, $rows);
        $this->assertSame('পেঁয়াজ - দেশী', $rows[1]['variety']);
        $this->assertSame('৬০.০০', $rows[1]['retail_min']);
        $this->assertSame('237.00', $rows[2]['retail_max']);
        $this->assertSame('2026-11-30', $rows[0]['price_date']);
    }

    public function test_market_report_table_is_parsed_by_header_words_and_skips_the_number_row(): void
    {
        $html = <<<'HTML'
<div id="printArea"><table>
<tr><th>পন্যের গ্রুপ</th><th>পন্যের নাম ও বিবরণ</th><th>পরিমাপ</th><th>খুচরা দর(টাকায়)সর্বনিম্ন দর</th><th>খুচরা দর(টাকায়)সর্বোচ্চ দর</th><th>পরিমাপ</th><th>পাইকারী দর(টাকায়)সর্বনিম্ন দর</th><th>পাইকারী দর(টাকায়)সর্বোচ্চ দর</th></tr>
<tr><td>১</td><td>২</td><td>৩</td><td>৪</td><td>৫</td><td>৬</td><td>৭</td><td>৮</td></tr>
<tr><td>চাল</td><td>মোটা চাল</td><td>কেজি</td><td>৫২</td><td>৫৫</td><td>কুইন্টাল</td><td>৪৬০০</td><td>৪৮০০</td></tr>
<tr><td></td><td>আলু (দেশী)</td><td>কেজি</td><td>৩০</td><td>৩৫</td><td>কেজি</td><td>২৪</td><td>২৬</td></tr>
</table></div>
HTML;

        $rows = (new DamReportParser)->parse($html);

        $this->assertCount(2, $rows);
        $this->assertSame(['group' => 'চাল', 'variety' => 'মোটা চাল', 'unit' => 'কেজি', 'wholesale_min' => '৪৬০০', 'wholesale_max' => '৪৮০০', 'retail_min' => '৫২', 'retail_max' => '৫৫'], $rows[0]);
        $this->assertSame('চাল', $rows[1]['group'], 'group carries down to rows that leave it blank');
        $this->assertSame([], (new DamReportParser)->parse('<table><tr><th>foo</th></tr></table>'));
        $this->assertSame([], (new DamReportParser)->parse(''));
    }

    public function test_ingestor_normalises_good_rows_and_explains_bad_ones(): void
    {
        $ingestor = new PriceIngestor;

        $row = $ingestor->normalise(['variety' => 'পেঁয়াজ - দেশী', 'district' => 'dhaka', 'unit' => 'কেজি', 'retail_min' => '৬৪.০০', 'retail_max' => '৬০', 'price_date' => '২০২৬-১১-২৯'], 'dam_ticker');
        $this->assertSame('onion', $row['commodity']);
        $this->assertSame('Dhaka', $row['district']);
        $this->assertSame('2026-11-29', $row['price_date']);
        $this->assertSame([60.0, 64.0], [$row['retail_min'], $row['retail_max']], 'reversed range is swapped');
        $this->assertNull($row['wholesale_min']);

        $cases = [
            'unknown_commodity' => ['variety' => 'মিষ্টি আলু', 'district' => 'Dhaka', 'retail_min' => 40, 'price_date' => '2026-11-29'],
            'bad_date' => ['variety' => 'আলু', 'district' => 'Dhaka', 'retail_min' => 40, 'price_date' => '2099-01-01'],
            'no_district' => ['variety' => 'আলু', 'retail_min' => 40, 'price_date' => '2026-11-29'],
            'unknown_unit' => ['variety' => 'আলু', 'district' => 'Dhaka', 'unit' => 'hali', 'retail_min' => 40, 'price_date' => '2026-11-29'],
            'price_out_of_range' => ['variety' => 'আলু', 'district' => 'Dhaka', 'retail_min' => 999999, 'price_date' => '2026-11-29'],
            'no_price' => ['variety' => 'আলু', 'district' => 'Dhaka', 'retail_min' => 'n/a', 'price_date' => '2026-11-29'],
        ];
        foreach ($cases as $expected => $raw) {
            $this->assertNull($ingestor->normalise($raw, 'test', $reason), $expected);
            $this->assertSame($expected, $reason);
        }

        $this->assertSame('rice', $ingestor->commodity('চাল (সরু) - বোরো'));
        $this->assertSame('chilli', $ingestor->commodity('কাঁচা মরিচ'));
        $this->assertSame(47.5, PriceIngestor::number('৪৫-৫০ টাকা'));
        $this->assertSame(3200.0, PriceIngestor::number('3,200'));
    }
}
