@php
    $bn = fn ($n, $d = 0) => strtr(number_format((float) $n, $d), ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
    $date = fn ($d) => $d ? $bn($d->format('d'), 0).'/'.$bn($d->format('m'), 0).'/'.strtr($d->format('Y'), ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']) : '—';
    $t = $summary['totals'];
    $statusBn = ['approved' => 'অনুমোদিত', 'adjusted' => 'সংশোধিত', 'pending' => 'অপেক্ষমাণ', 'rejected' => 'বাতিল'];
@endphp
<!doctype html>
<html lang="bn">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ফসল ক্ষতির প্রতিবেদন — {{ $event->name }}</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;600;700&display=swap">
<style>
    * { box-sizing: border-box; }
    body { font-family: 'Hind Siliguri', 'Noto Sans Bengali', sans-serif; color: #111; background: #fff; margin: 0; padding: 24px; font-size: 13px; line-height: 1.5; }
    .sheet { max-width: 960px; margin: 0 auto; }
    header { text-align: center; border-bottom: 2px solid #111; padding-bottom: 10px; margin-bottom: 14px; }
    header .l1 { font-size: 15px; font-weight: 600; }
    header .l2 { font-size: 19px; font-weight: 700; }
    header .l3 { font-size: 13px; }
    h1 { font-size: 17px; text-align: center; margin: 10px 0 4px; text-decoration: underline; }
    h2 { font-size: 14px; margin: 18px 0 6px; }
    .meta { display: grid; grid-template-columns: 1fr 1fr; gap: 2px 24px; margin: 8px 0 12px; }
    table { width: 100%; border-collapse: collapse; margin: 4px 0 8px; }
    th, td { border: 1px solid #444; padding: 4px 6px; text-align: left; vertical-align: top; }
    th { background: #eee; font-weight: 600; }
    td.n, th.n { text-align: right; white-space: nowrap; }
    tr.d td { font-weight: 700; background: #f6f6f6; }
    tr.c td { color: #333; font-size: 12px; }
    tr.c td:first-child { padding-left: 22px; }
    .tot td { font-weight: 700; border-top: 2px solid #111; }
    .seal { margin-top: 36px; display: grid; grid-template-columns: 1fr 1fr; gap: 40px; }
    .seal div { border-top: 1px solid #111; padding-top: 4px; text-align: center; }
    .audit { margin-top: 22px; font-size: 11px; color: #333; border: 1px dashed #777; padding: 8px; word-break: break-all; }
    .note { font-size: 11px; color: #444; }
    @media print { body { padding: 0; } @page { size: A4; margin: 14mm; } }
</style>
</head>
<body>
<div class="sheet">
    <header>
        <div class="l1">কৃষি সম্প্রসারণ অধিদপ্তর (DAE) ফরম্যাট</div>
        <div class="l2">ফসলের ক্ষয়ক্ষতির প্রতিবেদন</div>
        <div class="l3">
            {{ $summary['scope'] === 'national' ? 'জাতীয় সারসংক্ষেপ' : 'জেলা: '.$summary['scope'] }}
            · AgriNest দুর্যোগ সুরক্ষা
        </div>
    </header>

    <h1>{{ $type['bn'] ?? $event->type }} — {{ $event->name }}</h1>
    <div class="meta">
        <div><b>দুর্যোগের ধরন:</b> {{ $type['bn'] ?? $event->type }} ({{ $type['en'] ?? $event->type }})</div>
        <div><b>সময়কাল:</b> {{ $date($event->starts_on) }} — {{ $date($event->ends_on) }}</div>
        <div><b>আক্রান্ত জেলা:</b> {{ implode(', ', $event->districts ?? []) }}</div>
        <div><b>উপজেলা:</b> {{ $event->upazilas ? implode(', ', $event->upazilas) : 'সকল' }}</div>
        <div><b>প্রতিবেদন প্রস্তুত:</b> {{ $user->name }} ({{ $user->role === 'admin' ? 'প্রশাসক' : 'কৃষি কর্মকর্তা' }})</div>
        <div><b>তারিখ:</b> {{ $date(now()) }}</div>
    </div>

    <h2>১. সারসংক্ষেপ</h2>
    <table>
        <tr><th>ক্ষতিগ্রস্ত কৃষক</th><th class="n">রিপোর্ট</th><th class="n">যাচাইকৃত</th><th class="n">অপেক্ষমাণ</th><th class="n">বাতিল</th><th class="n">আক্রান্ত জমি (হে.)</th><th class="n">যাচাইকৃত ক্ষতি (মে. টন)</th><th class="n">যাচাইকৃত ক্ষতি (টাকা)</th></tr>
        <tr>
            <td class="n">{{ $bn($t['farmers']) }}</td><td class="n">{{ $bn($t['reports']) }}</td><td class="n">{{ $bn($t['verified']) }}</td><td class="n">{{ $bn($t['pending']) }}</td><td class="n">{{ $bn($t['rejected']) }}</td>
            <td class="n">{{ $bn($t['hectares'], 2) }}</td><td class="n">{{ $bn($t['verified_loss_tonnes'], 2) }}</td><td class="n">৳{{ $bn($t['verified_loss_bdt']) }}</td>
        </tr>
    </table>

    <h2>২. জেলা ও উপজেলাভিত্তিক ক্ষয়ক্ষতি</h2>
    <table>
        <tr><th>জেলা / উপজেলা / ফসল</th><th class="n">কৃষক</th><th class="n">আক্রান্ত জমি (হে.)</th><th class="n">যাচাইকৃত জমি (হে.)</th><th class="n">দাবিকৃত ক্ষতি (কেজি)</th><th class="n">যাচাইকৃত ক্ষতি (মে. টন)</th><th class="n">যাচাইকৃত ক্ষতি (টাকা)</th></tr>
        @forelse ($summary['districts'] as $d)
            <tr class="d"><td>{{ $d['district'] }}</td><td class="n">{{ $bn($d['farmers']) }}</td><td class="n">{{ $bn($d['hectares'], 2) }}</td><td class="n">{{ $bn($d['verified_hectares'], 2) }}</td><td class="n">{{ $bn($d['claimed_loss_kg']) }}</td><td class="n">{{ $bn($d['verified_loss_tonnes'], 2) }}</td><td class="n">৳{{ $bn($d['verified_loss_bdt']) }}</td></tr>
            @foreach ($d['upazilas'] as $u)
                <tr><td>&nbsp;&nbsp;{{ $u['upazila'] }}</td><td class="n">{{ $bn($u['farmers']) }}</td><td class="n">{{ $bn($u['hectares'], 2) }}</td><td class="n">{{ $bn($u['verified_hectares'], 2) }}</td><td class="n">{{ $bn($u['claimed_loss_kg']) }}</td><td class="n">{{ $bn($u['verified_loss_tonnes'], 2) }}</td><td class="n">৳{{ $bn($u['verified_loss_bdt']) }}</td></tr>
                @foreach ($u['crops'] as $c)
                    <tr class="c"><td>{{ $c['bn'] }}</td><td class="n"></td><td class="n">{{ $bn($c['hectares'], 2) }}</td><td class="n">{{ $bn($c['verified_hectares'], 2) }}</td><td class="n">{{ $bn($c['claimed_loss_kg']) }}</td><td class="n">{{ $bn($c['verified_loss_tonnes'], 2) }}</td><td class="n">৳{{ $bn($c['verified_loss_bdt']) }}</td></tr>
                @endforeach
            @endforeach
        @empty
            <tr><td colspan="7">এখনো কোনো রিপোর্ট নেই।</td></tr>
        @endforelse
        <tr class="tot"><td>মোট</td><td class="n">{{ $bn($t['farmers']) }}</td><td class="n">{{ $bn($t['hectares'], 2) }}</td><td class="n">{{ $bn($t['verified_hectares'], 2) }}</td><td class="n">{{ $bn($t['claimed_loss_kg']) }}</td><td class="n">{{ $bn($t['verified_loss_tonnes'], 2) }}</td><td class="n">৳{{ $bn($t['verified_loss_bdt']) }}</td></tr>
    </table>

    <h2>৩. ফসলভিত্তিক ক্ষয়ক্ষতি</h2>
    <table>
        <tr><th>ফসল</th><th class="n">রিপোর্ট</th><th class="n">আক্রান্ত জমি (হে.)</th><th class="n">যাচাইকৃত ক্ষতি (মে. টন)</th><th class="n">যাচাইকৃত ক্ষতি (টাকা)</th></tr>
        @foreach ($summary['crops'] as $c)
            <tr><td>{{ $c['bn'] }} ({{ $c['en'] }})</td><td class="n">{{ $bn($c['reports']) }}</td><td class="n">{{ $bn($c['hectares'], 2) }}</td><td class="n">{{ $bn($c['verified_loss_tonnes'], 2) }}</td><td class="n">৳{{ $bn($c['verified_loss_bdt']) }}</td></tr>
        @endforeach
    </table>

    @if ($beneficiaries->isNotEmpty())
        <h2>৪. যাচাইকৃত ক্ষতিগ্রস্ত কৃষকের তালিকা (জেলা: {{ $user->district }})</h2>
        <p class="note">গোপনীয়: শুধু ত্রাণ ও প্রণোদনা বিতরণের দাপ্তরিক কাজে ব্যবহারযোগ্য।</p>
        <table>
            <tr><th class="n">ক্রম</th><th>কৃষকের নাম</th><th>মোবাইল</th><th>উপজেলা / গ্রাম</th><th>জমি</th><th>ফসল</th><th>ক্ষতির ধরন</th><th class="n">ক্ষতি %</th><th class="n">ক্ষতি (কেজি)</th><th class="n">ক্ষতি (টাকা)</th><th>অবস্থা</th></tr>
            @foreach ($beneficiaries as $i => $r)
                <tr>
                    <td class="n">{{ $bn($i + 1) }}</td><td>{{ $r->farmer?->name }}</td><td>{{ $r->farmer?->phone }}</td><td>{{ $r->upazila ?? '—' }} / {{ $r->field?->village ?? '—' }}</td>
                    <td>{{ $r->field?->name }}</td><td>{{ $crops[$r->crop]['bn'] ?? $r->crop }}</td><td>{{ $damageTypes[$r->damage_type]['bn'] ?? $r->damage_type }}</td>
                    <td class="n">{{ $bn($r->verified_loss_pct) }}%</td><td class="n">{{ $bn($r->verified_loss_kg) }}</td><td class="n">৳{{ $bn($r->verified_loss_bdt) }}</td><td>{{ $statusBn[$r->status] ?? $r->status }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <p class="note">
        ক্ষতির হিসাব: জমির প্রত্যাশিত ফলন (AgriNest YieldMax) × ক্ষতির হার × কৃষি বিপণন অধিদপ্তরের (DAM) সর্বশেষ পাইকারি দর
        (না পেলে রেফারেন্স দর)। "যাচাইকৃত" অর্থ সংশ্লিষ্ট জেলার কৃষি কর্মকর্তা অনুমোদন বা সংশোধন করেছেন। পরিসংখ্যান উপজেলা পর্যন্ত।
    </p>

    <div class="seal">
        <div>প্রস্তুতকারী কর্মকর্তার স্বাক্ষর ও সিল</div>
        <div>অনুমোদনকারী কর্মকর্তার স্বাক্ষর ও সিল</div>
    </div>

    <div class="audit">
        <b>নিরীক্ষা (Audit):</b> এই প্রতিবেদন তৈরির ঘটনা AgriNest-এর হ্যাশ-শৃঙ্খলিত নিরীক্ষা লগে #{{ $entry->id }} নম্বরে লিপিবদ্ধ।<br>
        Audit chain head: {{ $entry->hash }}<br>
        Chain intact: {{ $chain['ok'] ? 'yes' : 'NO (broken at #'.$chain['broken_id'].')' }} · entries: {{ $chain['entries'] }}<br>
        Content SHA-256: {{ $sha }} · Generated {{ now()->toIso8601String() }}<br>
        AgriNest থেকে তৈরি; দাপ্তরিক স্বাক্ষর ও সিল ছাড়া এটি সরকারি দলিল নয়।
    </div>
</div>
</body>
</html>
