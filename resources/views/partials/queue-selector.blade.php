@php
    $selectedType = old('queue_type', $selectedQueueType ?? '');
    $selectedType = is_string($selectedType) ? $selectedType : '';
@endphp
<fieldset class="service-selector" @error('queue_type') aria-describedby="queue-type-error" @enderror>
    <legend>{{ __('queue.fields.service_legend') }}</legend>
    <div class="service-options">
        @foreach($queueTypes as $type)
            @php
                $registrationState = $registrationStates[$type->value] ?? null;
            @endphp
            <label class="service-option">
                <input type="radio" name="queue_type" value="{{ $type->value }}" required @checked($selectedType === $type->value) @error('queue_type') aria-invalid="true" @enderror>
                <span class="service-card">
                    <strong>{{ $type->label() }}</strong>
                    @if($registrationState)
                        <small class="registration-state"
                            data-registration-state="{{ $type->value }}"
                            data-service-label="{{ $type->label() }}"
                            data-status="{{ $registrationState['status'] }}"
                            data-blocked="{{ $registrationState['blocked'] ? 'true' : 'false' }}"
                            data-message="{{ $registrationState['message'] }}"
                            data-operation-reason="{{ $registrationState['operation_reason'] ?? '' }}"
                            data-operation-note="{{ $registrationState['operation_note'] ?? '' }}"
                            data-reopen-summary="{{ $registrationState['reopen_estimate']['summary'] ?? '' }}">{{ \Illuminate\Support\Str::after($registrationState['label'], __('queue.admission.prefix')) }}</small>
                    @else
                        <small>{{ __('queue.type_descriptions.'.$type->value) }}</small>
                    @endif
                </span>
            </label>
        @endforeach
    </div>
    @error('queue_type')<p class="field-error" id="queue-type-error">{{ $message }}</p>@enderror
    @isset($registrationStates)
        @php
            $selectedReg = $registrationStates[$selectedType] ?? null;
            $selectedDetail = '';
            if ($selectedReg) {
                if (!empty($selectedReg['operation_reason']) || !empty($selectedReg['operation_note'])) {
                    $selectedDetail = (!empty($selectedReg['operation_reason']) ? __('queue.admission.reason_prefix', ['reason' => $selectedReg['operation_reason']]) : '')
                        .(!empty($selectedReg['operation_note']) ? ((!empty($selectedReg['operation_reason']) ? ' ' : '').$selectedReg['operation_note']) : '');
                } elseif (!empty($selectedReg['reopen_estimate']['summary'])) {
                    $selectedDetail = $selectedReg['reopen_estimate']['summary'];
                }
            }
        @endphp
        <div class="registration-availability" data-registration-availability @empty($selectedReg['message']) hidden @endempty>
            <p class="registration-feedback" data-registration-feedback role="status">{{ $selectedReg['message'] ?? '' }}</p>
            <p class="registration-detail" data-registration-detail @if($selectedDetail === '') hidden @endif>{{ $selectedDetail }}</p>
            <button type="button" class="button secondary registration-alternative" data-registration-alternative hidden></button>
        </div>
    @endisset
</fieldset>
