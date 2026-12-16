@php
    /** @var \App\Models\TelemedicineInventoryShortage $shortage */
    $shortage = $getRecord();
    $events = $shortage->events()->limit(200)->get();
    $colors = [
        \App\Support\Operations\InventoryShortageLogbook::EVENT_REVIEWED => '#059669',
        \App\Support\Operations\InventoryShortageLogbook::EVENT_ADDED_TO_ORDER => '#2563eb',
        \App\Support\Operations\InventoryShortageLogbook::EVENT_LOADED_TO_NEW_ORDER => '#7c3aed',
        \App\Support\Operations\InventoryShortageLogbook::EVENT_SENT_IN_NEW_ORDER => '#2563eb',
        \App\Support\Operations\InventoryShortageLogbook::EVENT_REMOVED_FROM_NEW_ORDER => '#b45309',
    ];
@endphp

<ol style="display:flex;flex-direction:column;gap:10px;margin:0;padding:0;list-style:none;font-size:14px;">
    @foreach ($events as $event)
        <li wire:key="shortage-event-{{ $event->id }}" style="display:grid;grid-template-columns:10px minmax(0,1fr);gap:10px;">
            <span style="margin-top:6px;width:10px;height:10px;border-radius:999px;background:{{ $colors[$event->event] ?? '#6b7280' }};"></span>
            <div>
                <div style="font-weight:600;">{{ \App\Support\Operations\InventoryShortageLogbook::label($event->event) }}</div>
                <div style="opacity:.85;">{{ $event->description }}</div>
                <div style="font-size:12px;opacity:.6;">{{ $event->created_at?->format('d/m/Y h:i a') }} · {{ $event->user_name ?? 'SISTEMA' }}</div>
            </div>
        </li>
    @endforeach
    <li style="display:grid;grid-template-columns:10px minmax(0,1fr);gap:10px;">
        <span style="margin-top:6px;width:10px;height:10px;border-radius:999px;background:#9ca3af;"></span>
        <div>
            <div style="font-weight:600;">Registrada</div>
            <div style="opacity:.85;">Falla de inventario registrada{{ $shortage->case_code ? ' en el caso '.$shortage->case_code : '' }}.</div>
            <div style="font-size:12px;opacity:.6;">{{ $shortage->created_at?->format('d/m/Y h:i a') }} · {{ $shortage->created_by ?? 'SISTEMA' }}</div>
        </div>
    </li>
</ol>
