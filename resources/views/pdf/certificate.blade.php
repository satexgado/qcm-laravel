<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 0; }
    body { margin: 0; font-family: 'DejaVu Sans', sans-serif; color: #0f1b33; text-align: center; }
    .frame { position: fixed; top: 24px; left: 24px; right: 24px; bottom: 24px; border: 3px solid #0b2a5b; }
    .inner { position: fixed; top: 32px; left: 32px; right: 32px; bottom: 32px; border: 0.8px solid #0b2a5b; }
    .page { padding: 112px 80px 0; }
    .logo { min-height: 30px; }
    .logo img { max-height: 70px; max-width: 220px; }
    .org { margin-top: 14px; font-size: 12px; letter-spacing: 1px; text-transform: uppercase; color: #475569; }
    h1 { margin: 26px 0 0; font-size: 34px; color: #0b2a5b; }
    .lead { margin-top: 26px; font-size: 14px; color: #475569; }
    .name { margin: 14px 60px 0; padding-bottom: 8px; border-bottom: 1px solid #c5cfdf; font-size: 28px; font-weight: bold; }
    .what { margin-top: 20px; font-size: 16px; }
    .bottom { position: fixed; left: 90px; right: 90px; bottom: 70px; }
    .bottom td { vertical-align: bottom; font-size: 12px; }
    .sign { border-top: 1px solid #475569; padding-top: 6px; text-align: center; }
</style>
</head>
<body>
<div class="frame"></div>
<div class="inner"></div>
<div class="page">
    <div class="logo">@if($logo)<img src="{{ $logo }}" alt="">@endif</div>
    <div class="org">{{ $title }}</div>
    <h1>Attestation de réussite</h1>
    <div class="lead">Cette attestation est délivrée à</div>
    <div class="name">{{ $name }}</div>
    <div class="what">qui a réussi l'<b>{{ $test }}</b>.</div>
</div>
<div class="bottom">
    <table width="100%"><tr>
        <td width="40%" align="left">Fait le {{ $date }}</td>
        <td width="25%"></td>
        <td width="35%">
            <div style="height: 54px"></div>
            <div class="sign">
                @if($signerName)<b>{{ $signerName }}</b><br>@endif
                {{ $signerTitle ?: 'Signature' }}
            </div>
        </td>
    </tr></table>
</div>
</body>
</html>
