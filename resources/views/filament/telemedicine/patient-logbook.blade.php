{{-- Bitácora del paciente: registro y casos creados o asignados (TelemedicineOperationsLog). --}}
@php
    /** @var list<array{date: string, operation: string, case: string, description: string, observations: string, responsable: string}> $rows */
@endphp
<div style="display: flex; flex-direction: column; gap: 8px">
    <div style="font-size: 14px; font-weight: 600">Bitácora del paciente</div>
    @if ($rows === [])
        <p style="font-size: 13px; opacity: .7; margin: 0">Sin movimientos registrados.</p>
    @else
        <ol style="list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px">
            @foreach ($rows as $row)
                <li style="padding: 10px 12px; border-radius: 12px; border: 1px solid color-mix(in oklab, var(--gray-500) 22%, transparent); font-size: 13px; line-height: 1.45">
                    <div style="display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: baseline">
                        <strong>{{ $row['operation'] }}</strong>
                        @if ($row['case'] !== '')
                            <span style="font-family: ui-monospace, monospace; opacity: .8">{{ $row['case'] }}</span>
                        @endif
                        <span style="opacity: .7">{{ $row['date'] }} · {{ $row['responsable'] }}</span>
                    </div>
                    <div>{{ $row['description'] }}</div>
                    @if ($row['observations'] !== '' && $row['observations'] !== '—' && $row['observations'] !== 'registro')
                        <div style="opacity: .75">{{ $row['observations'] }}</div>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
</div>
