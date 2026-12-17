{{-- Bitácora del paciente: registro, casos creados o asignados y correcciones de datos (TelemedicineOperationsLog + telemedicine_patient_data_changes). --}}
@php
    /** @var list<array{date: string, operation: string, case: string, description: string, observations: string, responsable: string}> $rows */
    /** @var list<array{date: string, label: string, old: string, new: string, origin: string, user: string, case: string}> $changes */
    $changes ??= [];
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

    <div style="font-size: 14px; font-weight: 600; margin-top: 8px">Correcciones de datos</div>
    @if ($changes === [])
        <p style="font-size: 13px; opacity: .7; margin: 0">No se han corregido datos de este paciente.</p>
    @else
        <div style="overflow-x: auto">
            <table style="width: 100%; border-collapse: collapse; font-size: 13px; line-height: 1.4">
                <thead>
                    <tr style="text-align: left; opacity: .7">
                        <th style="padding: 6px 8px">Fecha</th>
                        <th style="padding: 6px 8px">Dato</th>
                        <th style="padding: 6px 8px">Antes</th>
                        <th style="padding: 6px 8px">Después</th>
                        <th style="padding: 6px 8px">Quién y desde dónde</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($changes as $change)
                        <tr style="border-top: 1px solid color-mix(in oklab, var(--gray-500) 22%, transparent); vertical-align: top">
                            <td style="padding: 6px 8px; white-space: nowrap">{{ $change['date'] }}</td>
                            <td style="padding: 6px 8px; font-weight: 600">{{ $change['label'] }}</td>
                            <td style="padding: 6px 8px; opacity: .75; word-break: break-word">{{ $change['old'] }}</td>
                            <td style="padding: 6px 8px; word-break: break-word">{{ $change['new'] }}</td>
                            <td style="padding: 6px 8px">
                                {{ $change['user'] }}<br>
                                <span style="opacity: .7">{{ $change['origin'] }}@if ($change['case'] !== '') · {{ $change['case'] }}@endif</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
