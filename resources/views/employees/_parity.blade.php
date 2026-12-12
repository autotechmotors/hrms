@php
    $parity = $parity ?? null;
@endphp
@if(is_array($parity) && ($parity['status'] ?? 'unavailable') !== 'unavailable')
    @php
        $inFace = (int) ($parity['in']['face'] ?? 0);
        $inFinger = (int) ($parity['in']['finger'] ?? 0);
        $outFace = (int) ($parity['out']['face'] ?? 0);
        $outFinger = (int) ($parity['out']['finger'] ?? 0);
        $state = $parity['status'];
        $pillClass = match ($state) {
            'synced' => 'ok',
            'mismatch' => 'er',
            default => 'mu',
        };
        $pillText = match ($state) {
            'synced' => 'IN = OUT · '.$inFace.'F '.$inFinger.'P',
            'mismatch' => 'IN '.$inFace.'F '.$inFinger.'P ≠ OUT '.$outFace.'F '.$outFinger.'P',
            default => 'IN 0F 0P · OUT 0F 0P',
        };
        $pillTitle = match ($state) {
            'synced' => "Both IN and OUT match (Face: {$inFace}, Finger: {$inFinger})",
            'mismatch' => "IN has {$inFace} face, {$inFinger} finger; OUT has {$outFace} face, {$outFinger} finger. Click Sync to match both.",
            default => 'No face or fingerprint on IN or OUT yet.',
        };
    @endphp
    <div class="ac-parity">
        <span class="el-pill {{ $pillClass }}" title="{{ $pillTitle }}"><span class="el-dot"></span>{{ $pillText }}</span>
    </div>
@endif
