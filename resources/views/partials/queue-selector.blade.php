@php($selectedType = old('queue_type', $selectedQueueType ?? ''))
@php($selectedType = is_string($selectedType) ? $selectedType : '')
<fieldset class="service-selector" @error('queue_type') aria-describedby="queue-type-error" @enderror>
    <legend>Jenis layanan</legend>
    <div class="service-options">
        @foreach($queueTypes as $type)
            @php($registrationState = $registrationStates[$type->value] ?? null)
            <label class="service-option">
                <input type="radio" name="queue_type" value="{{ $type->value }}" required @checked($selectedType === $type->value) @error('queue_type') aria-invalid="true" @enderror>
                <span class="service-card">
                    <strong>{{ $type->label() }}</strong>
                    @if($registrationState)
                        <small class="registration-state" data-registration-state="{{ $type->value }}" data-service-label="{{ $type->label() }}" data-status="{{ $registrationState['status'] }}" data-blocked="{{ $registrationState['blocked'] ? 'true' : 'false' }}" data-message="{{ $registrationState['message'] }}">{{ \Illuminate\Support\Str::after($registrationState['label'], 'Pendaftaran ') }}</small>
                    @else
                        <small>{{ $type === \App\Enums\QueueType::DineIn ? 'Layanan di restoran' : 'Layanan bawa pulang' }}</small>
                    @endif
                </span>
            </label>
        @endforeach
    </div>
    @error('queue_type')<p class="field-error" id="queue-type-error">{{ $message }}</p>@enderror
    @isset($registrationStates)
        <div class="registration-availability" data-registration-availability @empty($registrationStates[$selectedType]['message']) hidden @endempty>
            <p class="registration-feedback" data-registration-feedback role="status">{{ $registrationStates[$selectedType]['message'] ?? '' }}</p>
            <button type="button" class="button secondary registration-alternative" data-registration-alternative hidden></button>
        </div>
    @endisset
</fieldset>
