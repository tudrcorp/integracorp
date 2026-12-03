@php
    /** @var array<string, mixed> $preview */
    $money = static fn (float|int $value): string => 'US$ '.number_format((float) $value, 2, ',', '.');
    $before = $preview['before'];
    $after = $preview['after'];
    $rows = [
        ['Población', $before['persons'], $after['persons'], fn ($v) => number_format((int) $v, 0, ',', '.')],
        ['Tarifa anual', $before['fee_anual'], $after['fee_anual'], $money],
        ['Cuota por periodo', $before['total_amount'], $after['total_amount'], $money],
    ];
@endphp

<div class="space-y-3 text-sm">
    @if ($preview['blockers'] !== [])
        <div class="rounded-xl px-4 py-3 ring-1 ring-inset bg-rose-50 text-rose-800 ring-rose-600/20 dark:bg-rose-500/10 dark:text-rose-200 dark:ring-rose-400/30" role="alert">
            <p class="font-semibold">No se puede reactivar todavía</p>
            <ul class="mt-1 list-disc ps-5 space-y-0.5">
                @foreach ($preview['blockers'] as $blocker)
                    <li>{{ $blocker }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="rounded-xl ring-1 ring-gray-950/10 dark:ring-white/10 overflow-hidden">
        <table class="w-full text-left">
            <thead class="bg-gray-50 dark:bg-white/5 text-xs text-gray-500 dark:text-gray-400">
                <tr>
                    <th class="px-3 py-2 font-medium">{{ $preview['owner_dropped'] ? 'La afiliación vuelve a ACTIVA' : 'La afiliación sigue activa' }}</th>
                    <th class="px-3 py-2 font-medium text-right">Hoy</th>
                    <th class="px-3 py-2 font-medium text-right">Después</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-950/5 dark:divide-white/5">
                @foreach ($rows as [$label, $from, $to, $format])
                    <tr>
                        <td class="px-3 py-2 text-gray-600 dark:text-gray-300">{{ $label }}</td>
                        <td class="px-3 py-2 text-right tabular-nums text-gray-500">{{ $format($from) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums font-semibold text-gray-950 dark:text-white">{{ $format($to) }}</td>
                    </tr>
                @endforeach
                @if ($preview['owner_dropped'])
                    <tr>
                        <td class="px-3 py-2 text-gray-600 dark:text-gray-300">Fecha de activación</td>
                        <td class="px-3 py-2 text-right text-gray-500">—</td>
                        <td class="px-3 py-2 text-right font-semibold text-gray-950 dark:text-white">{{ $preview['activated_at'] ?? '—' }} <span class="font-normal text-gray-500">(la original)</span></td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>

    <div>
        <p class="font-medium text-gray-950 dark:text-white">{{ count($preview['affiliates']) }} afiliado(s) vuelven a ACTIVO</p>
        @if ($preview['affiliates'] !== [])
            <ul class="mt-1 space-y-0.5 text-gray-600 dark:text-gray-300">
                @foreach (array_slice($preview['affiliates'], 0, 8) as $affiliate)
                    <li>{{ $affiliate['name'] }} · C.I. {{ $affiliate['document'] }} · {{ $money($affiliate['fee']) }} anual
                        @if ($affiliate['patients'] > 0)
                            <span class="text-gray-500">· su ficha de telemedicina vuelve a vigente</span>
                        @endif
                    </li>
                @endforeach
                @if (count($preview['affiliates']) > 8)
                    <li class="text-gray-500">… y {{ count($preview['affiliates']) - 8 }} más.</li>
                @endif
            </ul>
        @endif
    </div>

    @if ($preview['owner_dropped'])
        <div>
            <p class="font-medium text-gray-950 dark:text-white">Cobranza</p>
            @if ($preview['restore'] !== [])
                <p class="text-gray-600 dark:text-gray-300">Vuelven a «POR PAGAR» las cuotas que anuló la baja:</p>
                <ul class="mt-1 list-disc ps-5 text-gray-600 dark:text-gray-300">
                    @foreach ($preview['restore'] as $collection)
                        <li>Aviso {{ $collection['invoice'] }} · vence {{ $collection['due'] ?? '—' }}</li>
                    @endforeach
                </ul>
            @else
                <p class="text-gray-600 dark:text-gray-300">No hay cuotas anuladas por la baja para restituir.</p>
            @endif
            <p class="mt-1 text-xs text-gray-500">Los avisos POR PAGAR del año quedan con la cuota de la tabla. Las cuotas vencidas antes de la baja siguen como deuda. Lo pagado no cambia.</p>
        </div>
    @endif

    @foreach ($preview['warnings'] as $warning)
        <div class="rounded-xl px-4 py-2 ring-1 ring-inset bg-amber-50 text-amber-900 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/30">{{ $warning }}</div>
    @endforeach
</div>
