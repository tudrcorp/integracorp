<div>
    @if ($lastResult !== null)
        {{-- Confirmación visible: el tercero valida de un vistazo que todo quedó bien. --}}
        <section class="card hero" role="status" aria-live="polite">
            <div class="icon ok">✓</div>
            <h1>{{ $lastResult['completed'] ? 'Comprobante recibido · Caso finalizado' : 'Comprobante recibido' }}</h1>
            <p class="muted">
                {{ $lastResult['completed']
                    ? 'Listo. La entrega quedó registrada y la orden de servicio se finalizó. Ya puede cerrar esta página.'
                    : 'La foto quedó registrada. Aún faltan medicamentos por comprobar.' }}
            </p>
            <ul class="list">
                @foreach ($lastResult['uploaded_now'] as $name)
                    <li>✅ {{ $name }}</li>
                @endforeach
                @if ($lastResult['finalized_orders'] !== [])
                    <li>📄 Orden finalizada: <strong>{{ implode(', ', $lastResult['finalized_orders']) }}</strong></li>
                @endif
                <li>🕒 {{ now()->format('d/m/Y h:i A') }}</li>
            </ul>
        </section>

        @if (! $lastResult['completed'] && $state === 'active')
            <button type="button" class="btn btn-primary" wire:click="uploadAnother">
                📷 Cargar foto de los demás medicamentos ({{ $lastResult['pending'] }})
            </button>
        @endif
    @elseif ($state !== 'active')
        <section class="card hero" role="status">
            @if ($state === 'completed')
                <div class="icon ok">✓</div>
                <h1>Comprobante ya cargado</h1>
            @elseif ($state === 'closed')
                <div class="icon ok">✓</div>
                <h1>Ya fue gestionado</h1>
            @elseif ($state === 'expired')
                <div class="icon warn">⏱</div>
                <h1>El link venció</h1>
            @else
                <div class="icon err">!</div>
                <h1>Link no válido</h1>
            @endif
            <p class="muted">{{ $state === 'invalid' ? 'Revise que abrió el link completo que le enviaron. Si el problema sigue, pida uno nuevo al médico.' : $stateMessage }}</p>

            @if ($view !== null && in_array($state, ['completed', 'closed'], true))
                <ul class="list">
                    @foreach ($view['items'] as $item)
                        <li>{{ $item['status'] === 'uploaded' ? '✅' : '•' }} {{ $item['name'] }} × {{ $item['quantity'] }}</li>
                    @endforeach
                </ul>
            @endif
        </section>
    @else
        <section class="card">
            <h1>Foto del comprobante de entrega</h1>
            <p class="muted">Marque los medicamentos que se ven en la foto, tómela y envíe. Toma menos de un minuto.</p>
            <div class="meta">
                <div><b>Paciente</b>{{ $view['patient'] }}</div>
                <div><b>Médico</b>{{ $view['doctor'] }}</div>
                <div><b>Orden</b>{{ implode(', ', $view['orders']) ?: '—' }}</div>
                <div><b>Vence</b>{{ $view['expires_at']?->format('d/m h:i A') }}</div>
            </div>
        </section>

        <form wire:submit="submit">
            <section class="card">
                <p class="step"><i>1</i> ¿Qué medicamentos aparecen en la foto?</p>

                @error('selected')
                    <div class="alert err">{{ $message }}</div>
                @enderror

                @foreach ($view['items'] as $item)
                    @if ($item['status'] === 'pending')
                        <label class="med {{ in_array($item['id'], array_map('intval', $selected), true) ? 'checked' : '' }}" wire:key="med-{{ $item['id'] }}">
                            <input type="checkbox" value="{{ $item['id'] }}" wire:model.live="selected">
                            <span>
                                <span class="name">{{ $item['name'] }}</span><br>
                                <span class="qty">Cantidad: {{ $item['quantity'] }}</span>
                            </span>
                        </label>
                    @else
                        <div class="med done" wire:key="med-{{ $item['id'] }}">
                            <span>
                                <span class="name">{{ $item['name'] }}</span><br>
                                <span class="qty">Cantidad: {{ $item['quantity'] }}</span>
                            </span>
                            <span class="badge {{ $item['status'] === 'uploaded' ? 'ok' : 'closed' }}">{{ $item['status'] === 'uploaded' ? '✓ Con comprobante' : 'Gestionado' }}</span>
                        </div>
                    @endif
                @endforeach
            </section>

            <section class="card"
                x-data="{ uploading: false, progress: 0 }"
                x-on:livewire-upload-start="uploading = true; progress = 0"
                x-on:livewire-upload-finish="uploading = false"
                x-on:livewire-upload-cancel="uploading = false"
                x-on:livewire-upload-error="uploading = false"
                x-on:livewire-upload-progress="progress = $event.detail.progress">
                <p class="step"><i>2</i> Tome la foto del comprobante</p>

                @error('photo')
                    <div class="alert err" role="alert">{{ $message }}</div>
                @enderror

                <input id="receipt-camera" class="hidden-input" type="file" accept="image/*" capture="environment" wire:model="photo">
                <input id="receipt-gallery" class="hidden-input" type="file" accept="image/*,application/pdf" wire:model="photo">

                <div x-show="uploading" x-cloak style="margin-bottom: 12px;">
                    <p class="muted" style="margin-bottom: 6px;">Subiendo la foto… <span x-text="progress + '%'"></span></p>
                    <div class="progress"><div x-bind:style="'width:' + progress + '%'"></div></div>
                </div>

                @if ($photo)
                    <div class="preview" style="margin-bottom: 10px;">
                        @if ($isImage)
                            <img src="{{ $photo->temporaryUrl() }}" alt="Vista previa del comprobante">
                        @else
                            <div class="file-chip">📄 {{ $photo->getClientOriginalName() }}</div>
                        @endif
                    </div>
                    <button type="button" class="btn btn-light" wire:click="removePhoto" x-bind:disabled="uploading">↺ Repetir foto</button>
                @else
                    <div class="row" x-show="! uploading">
                        <label for="receipt-camera" class="btn btn-camera">📷 Tomar foto</label>
                        <label for="receipt-gallery" class="btn btn-light">🖼 Elegir de la galería o PDF</label>
                    </div>
                @endif
            </section>

            <section class="card">
                <p class="step"><i>3</i> Envíe el comprobante</p>
                <button type="submit" class="btn btn-ok"
                    wire:loading.attr="disabled" wire:target="submit,photo"
                    @disabled(! $photo || $selected === [])>
                    <span wire:loading.remove wire:target="submit">✓ Enviar comprobante</span>
                    <span wire:loading wire:target="submit">Enviando y finalizando…</span>
                </button>
                @if (! $photo || $selected === [])
                    <p class="muted" style="margin-top: 8px; text-align: center;">{{ $selected === [] ? 'Marque al menos un medicamento.' : 'Primero tome la foto.' }}</p>
                @endif
            </section>
        </form>
    @endif
</div>
