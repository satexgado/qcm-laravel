@php
    // Décor vectoriel pleine page (A4 paysage à 96 ppp : 1123 × 794) : net à l'impression, sans image à embarquer.
    $navy = '#0b2a5b';
    $gold = '#b08a3e';
    $goldLight = '#d8bd7e';
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1123" height="794" viewBox="0 0 1123 794">'
        .'<rect x="0" y="0" width="1123" height="794" fill="#fdfbf6"/>'
        // Angles bleu nuit et liserés dorés (haut gauche, bas droit)
        ."<path d=\"M0 0 L225 0 L0 157 Z\" fill=\"$navy\"/><path d=\"M225 0 L254 0 L0 177 L0 157 Z\" fill=\"$gold\"/><path d=\"M263 0 L269 0 L0 188 L0 183 Z\" fill=\"$goldLight\"/>"
        ."<path d=\"M1123 794 L898 794 L1123 637 Z\" fill=\"$navy\"/><path d=\"M898 794 L869 794 L1123 617 L1123 637 Z\" fill=\"$gold\"/><path d=\"M860 794 L854 794 L1123 606 L1123 611 Z\" fill=\"$goldLight\"/>"
        // Double cadre
        ."<rect x=\"34\" y=\"34\" width=\"1055\" height=\"726\" fill=\"none\" stroke=\"$gold\" stroke-width=\"2.5\"/>"
        ."<rect x=\"43\" y=\"43\" width=\"1037\" height=\"708\" fill=\"none\" stroke=\"$goldLight\" stroke-width=\"0.8\"/>"
        // Séparateur sous le titre
        ."<line x1=\"431\" y1=\"306\" x2=\"541\" y2=\"306\" stroke=\"$gold\" stroke-width=\"1.2\"/><line x1=\"582\" y1=\"306\" x2=\"692\" y2=\"306\" stroke=\"$gold\" stroke-width=\"1.2\"/>"
        ."<path d=\"M561.5 298 L570 306 L561.5 314 L553 306 Z\" fill=\"$gold\"/>"
        // Sceau : rubans, médaille, étoile
        ."<path d=\"M537 668 L517 736 L537 726 L551 742 L564 674 Z\" fill=\"$navy\"/><path d=\"M586 668 L606 736 L586 726 L572 742 L559 674 Z\" fill=\"$navy\"/>"
        ."<circle cx=\"561.5\" cy=\"646\" r=\"46\" fill=\"$gold\"/><circle cx=\"561.5\" cy=\"646\" r=\"39\" fill=\"none\" stroke=\"#fdfbf6\" stroke-width=\"1.5\"/><circle cx=\"561.5\" cy=\"646\" r=\"33\" fill=\"$goldLight\"/>"
        .'<path d="M561.5 623 L567.4 638.9 L584.3 639.6 L571 650.1 L575.6 666.4 L561.5 657 L547.4 666.4 L552 650.1 L538.7 639.6 L555.6 638.9 Z" fill="#fdfbf6"/>'
        .'</svg>';
    $length = mb_strlen($name);
    $nameSize = $length > 46 ? 26 : ($length > 30 ? 34 : 44);
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 0; }
    body { margin: 0; font-family: 'DejaVu Serif', serif; color: #0f1b33; text-align: center; }
    .decor { position: fixed; top: 0; left: 0; width: 1123px; height: 794px; }
    .at { position: fixed; left: 110px; width: 903px; }
    .logo { top: 60px; height: 66px; }
    .logo img { max-height: 66px; max-width: 220px; }
    .org { top: 138px; font-family: 'DejaVu Sans', sans-serif; font-size: 12px; font-weight: bold; letter-spacing: 3px; text-transform: uppercase; color: #6b5a33; }
    .title { top: 164px; font-size: 54px; font-weight: bold; letter-spacing: 8px; text-transform: uppercase; color: #0b2a5b; }
    .subtitle { top: 244px; font-size: 22px; font-style: italic; color: #9a7630; }
    .lead { top: 340px; font-size: 14px; color: #475569; }
    .name { top: 372px; font-weight: bold; font-style: italic; color: #0b2a5b; }
    .rule { position: fixed; top: 444px; left: 261px; width: 600px; border-top: 1px solid #d8bd7e; }
    .what { top: 468px; font-size: 16px; color: #334155; line-height: 1.7; }
    .what b { color: #0b2a5b; }
    .date { position: fixed; top: 646px; left: 183px; width: 250px; }
    .sign { position: fixed; top: 646px; left: 690px; width: 250px; }
    .line { border-top: 1px solid #0b2a5b; padding-top: 7px; font-size: 13px; }
    .hint { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; letter-spacing: 1.5px; text-transform: uppercase; color: #6b7280; }
</style>
</head>
<body>
<img class="decor" src="data:image/svg+xml;base64,{{ base64_encode($svg) }}" alt="">
<div class="at logo">@if($logo)<img src="{{ $logo }}" alt="">@endif</div>
<div class="at org">{{ $title }}</div>
<div class="at title">Attestation</div>
<div class="at subtitle">de réussite</div>
<div class="at lead">Cette attestation est fièrement décernée à</div>
<div class="at name" style="font-size: {{ $nameSize }}px">{{ $name }}</div>
<div class="rule"></div>
<div class="at what">pour avoir réussi avec succès l'<b>{{ $test }}</b>.</div>
<div class="date">
    <div class="line">{{ $date }}<br><span class="hint">Date</span></div>
</div>
<div class="sign">
    <div class="line">
        @if($signerName)<b>{{ $signerName }}</b><br>@endif
        <span class="hint">{{ $signerTitle ?: 'Signature' }}</span>
    </div>
</div>
</body>
</html>
