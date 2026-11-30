<input type="hidden" name="operation_id" value="{{ old('operation_id', $operation) }}">
<input type="hidden" name="access_token" value="{{ $token }}">

<label for="customer_name">{{ __('queue.fields.customer_name') }}</label>
<input id="customer_name" name="customer_name" value="{{ old('customer_name') }}" autocomplete="name" maxlength="120" required placeholder="{{ __('queue.fields.customer_name_placeholder') }}" @error('customer_name') aria-invalid="true" aria-describedby="customer-name-error" @enderror>
@error('customer_name')
    <p class="field-error" id="customer-name-error">{{ $message }}</p>
@enderror

<label for="phone">{{ __('queue.fields.phone') }} <span class="optional">{{ __('queue.fields.optional') }}</span></label>
<input id="phone" name="phone" type="tel" value="{{ old('phone') }}" autocomplete="tel" maxlength="40" placeholder="{{ __('queue.fields.phone_placeholder') }}" aria-describedby="phone-help{{ $errors->has('phone') ? ' phone-error' : '' }}" @error('phone') aria-invalid="true" @enderror>
<small class="field-help" id="phone-help">{{ __('queue.fields.phone_help') }}</small>
@error('phone')
    <p class="field-error" id="phone-error">{{ $message }}</p>
@enderror

@php($isStaffForm = $isStaffForm ?? false)
@php($maxPartySize = $isStaffForm ? \App\Http\Requests\JoinQueueRequest::STORAGE_MAX_PARTY_SIZE : \App\Http\Requests\JoinQueueRequest::CUSTOMER_MAX_PARTY_SIZE)
<label for="party_size">{{ __('queue.fields.party_size') }}</label>
<div class="stepper">
    <button type="button" data-step="-1" aria-label="{{ __('queue.fields.party_decrease') }}" aria-controls="party_size">−</button>
    <input id="party_size" name="party_size" type="number" inputmode="numeric" min="1" max="{{ $maxPartySize }}" value="{{ old('party_size', 2) }}" required aria-describedby="party-size-help{{ $errors->has('party_size') ? ' party-size-error' : '' }}" @error('party_size') aria-invalid="true" @enderror>
    <button type="button" data-step="1" aria-label="{{ __('queue.fields.party_increase') }}" aria-controls="party_size">+</button>
</div>
<small class="field-help" id="party-size-help">{{ $isStaffForm ? __('queue.fields.party_help_staff') : __('queue.fields.party_help') }}</small>
@error('party_size')
    <p class="field-error" id="party-size-error">{{ $message }}</p>
@enderror
