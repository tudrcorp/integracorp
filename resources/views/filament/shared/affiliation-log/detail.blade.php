{{-- Detalle de un evento de la bitácora de afiliaciones: qué pasó, quién, cuándo y el antes/después. --}}
@php
    /** @var \App\Models\AffiliationLogEntry $entry */
    $changes = (array) ($entry->details['changes'] ?? []);
    $created = str_ends_with($entry->event, '.created');
@endphp
<div class="alog">
    <p class="alog-title">{{ $entry->title }}</p>

    <dl class="alog-meta">
        <div><dt>Fecha</dt><dd>{{ $entry->occurred_at->format('d/m/Y h:i:s A') }}</dd></div>
        <div><dt>Quién</dt><dd>{{ $entry->user_name ?: 'Sistema' }}{{ $origin ? ' · '.$origin : '' }}</dd></div>
        @if ($entry->affiliate_name)
            <div><dt>Afiliado</dt><dd>{{ $entry->affiliate_name }}</dd></div>
        @endif
    </dl>

    @if ($changes !== [])
        <div class="alog-table-wrap">
            <table class="alog-table">
                <thead>
                    <tr>
                        <th scope="col">Campo</th>
                        @unless ($created)
                            <th scope="col">Antes</th>
                        @endunless
                        <th scope="col">{{ $created ? 'Valor' : 'Después' }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($changes as $change)
                        <tr>
                            <td class="alog-field">{{ $change['label'] ?? $change['field'] ?? '' }}</td>
                            @unless ($created)
                                <td class="alog-old">{{ $change['old'] ?? '—' }}</td>
                            @endunless
                            <td class="alog-new">{{ $change['new'] ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="alog-muted">Este evento no tiene cambios de campos que mostrar.</p>
    @endif

    <style>
        .alog{display:flex;flex-direction:column;gap:14px}
        .alog-title{margin:0;font-size:15px;font-weight:600;line-height:1.45}
        .alog-meta{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin:0}
        .alog-meta div{padding:10px 12px;border-radius:12px;background:rgba(148,163,184,.12)}
        .alog-meta dt{font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;opacity:.7}
        .alog-meta dd{margin:2px 0 0;font-size:13px;font-weight:600}
        .alog-table-wrap{overflow-x:auto;border:1px solid rgba(148,163,184,.3);border-radius:12px}
        .alog-table{width:100%;border-collapse:collapse;font-size:13px}
        .alog-table th{padding:9px 12px;text-align:left;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;opacity:.7}
        .alog-table td{padding:9px 12px;border-top:1px solid rgba(148,163,184,.25);vertical-align:top;word-break:break-word}
        .alog-field{font-weight:600;white-space:nowrap}
        .alog-old{color:#B91C1C;text-decoration:line-through;text-decoration-color:rgba(185,28,28,.4)}
        .alog-new{color:#15803D;font-weight:600}
        .dark .alog-old{color:#FCA5A5}
        .dark .alog-new{color:#86EFAC}
        .alog-muted{margin:0;font-size:13px;opacity:.7}
    </style>
</div>
