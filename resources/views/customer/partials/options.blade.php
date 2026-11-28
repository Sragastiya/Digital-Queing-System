<div class="customer-options">
    <h2 id="ticket-options-title">{{ __('queue.options.title') }}</h2>
    <p class="option-identity">{{ $ticket->queue_type->label() }} · <strong>{{ $ticket->displayNumber() }}</strong></p>
    <a class="button full" href="{{ route('ticket.show', ['token' => $token]) }}" data-close-options autofocus>{{ __('queue.options.stay') }}</a>

    @if($operationMode->value === 'paused')
        <p class="notice">{{ __('queue.options.paused_notice') }}</p>
    @elseif($ticket->status === \App\Enums\TicketStatus::Waiting)
        <details class="queue-option">
            <summary>{{ __('queue.options.switch_summary') }} <span>{{ __('queue.options.switch_hint', ['service' => $destination->label()]) }}</span></summary>
            <p>{{ __('queue.options.switch_copy') }}</p>
            <form method="post" action="{{ route('ticket.switch', ['token' => $token]) }}"
                  data-confirm="{{ __('queue.options.switch_confirm_title', ['service' => $destination->label()]) }}"
                  data-confirm-copy="{{ __('queue.options.switch_confirm_copy') }}"
                  data-confirm-label="{{ __('queue.options.switch_confirm_label') }}" data-confirm-kind="change">
                @csrf
                <input type="hidden" name="operation_id" value="{{ $operations['switch'] }}">
                <input type="hidden" name="queue_type" value="{{ $destination->value }}">
                <button class="button secondary full" data-loading-label="{{ __('queue.options.switch_loading') }}">{{ __('queue.options.switch_button', ['service' => $destination->label()]) }}</button>
            </form>
        </details>
        <details class="queue-option">
            <summary>{{ __('queue.options.give_summary') }} <span>{{ __('queue.options.give_hint') }}</span></summary>
            <p>{{ __('queue.options.give_copy') }}</p>
            <form method="post" action="{{ route('ticket.give', ['token' => $token]) }}"
                  data-confirm="{{ __('queue.options.give_confirm_title') }}"
                  data-confirm-copy="{{ __('queue.options.give_confirm_copy') }}"
                  data-confirm-label="{{ __('queue.options.give_confirm_label') }}" data-confirm-kind="change">
                @csrf
                <input type="hidden" name="operation_id" value="{{ $operations['give'] }}">
                <button class="button secondary full" data-loading-label="{{ __('queue.options.give_loading') }}">{{ __('queue.options.give_button') }}</button>
            </form>
        </details>
    @else
        <p class="notice">{{ __('queue.options.called_notice') }}</p>
    @endif

    <details class="queue-option cancellation-option" @if(old('reason') || $errors->has('reason')) open @endif>
        <summary>{{ __('queue.options.cancel_summary') }} <span>{{ __('queue.options.cancel_hint') }}</span></summary>
        <form method="post" action="{{ route('ticket.cancel', ['token' => $token]) }}"
              data-confirm="{{ __('queue.options.cancel_confirm_title', ['service' => $ticket->queue_type->label(), 'number' => $ticket->displayNumber()]) }}" class="cancel-ticket">
            @csrf
            <input type="hidden" name="operation_id" value="{{ $operations['cancel'] }}">
            <label for="customer-cancellation-reason">{{ __('queue.options.cancel_reason_label') }}</label>
            <select name="reason" id="customer-cancellation-reason" required @if($errors->has('reason')) aria-invalid="true" @endif>
                <option value="">{{ __('queue.options.cancel_reason_placeholder') }}</option>
                @foreach($customerReasons as $reason)
                    <option value="{{ $reason->value }}" @selected(old('reason') === $reason->value)>{{ $reason->label() }}</option>
                @endforeach
            </select>
            <button class="button danger full" data-loading-label="{{ __('queue.options.cancel_loading') }}">{{ __('queue.options.cancel_button') }}</button>
        </form>
    </details>
</div>
