@extends('layout')
@section('title', __('queue.ticket.title'))
@section('content')
@php
    $isTerminal = $ticket->status->isTerminal();
    $isPaused = $operationMode->value === 'paused';
    $steps = [
        'waiting' => __('queue.statuses.waiting'),
        'called' => __('queue.statuses.called'),
        'arrived' => __('queue.statuses.arrived'),
        'completed' => __('queue.statuses.completed'),
    ];
    $currentStep = array_search($ticket->status->value, array_keys($steps), true);
@endphp
<div data-ticket-poll="{{ route('ticket.status', ['token' => $token]) }}" data-queue-type="{{ $ticket->queue_type->value }}" data-status="{{ $ticket->status->value }}" data-operation-mode="{{ $operationMode->value }}" data-operation-reason="{{ $operationReason?->value ?? '' }}" data-operation-note="{{ $operationNote ?? '' }}" data-paused-at="{{ $pausedAt?->toIso8601String() }}" data-terminal="{{ $isTerminal ? 'true' : 'false' }}">
    <h1>{{ $ticket->queue_type->label() }}</h1>
    <div class="refresh-row">
        <p class="refresh-state" id="refresh-state" role="status" aria-live="polite">{{ $isTerminal ? __('queue.ticket.ended') : __('queue.ticket.auto_refresh') }}</p>
        @unless($isTerminal)<button type="button" class="refresh-button" data-refresh>{{ __('queue.ticket.refresh') }}</button>@endunless
    </div>

    @if($ticket->status === \App\Enums\TicketStatus::Waiting)
        <section class="position-card" aria-label="{{ __('queue.ticket.position_aria') }}">
            <div><strong data-ahead>{{ $snapshot['ahead'] }}</strong><small>{{ __('queue.ticket.ahead_label') }} · <span data-people-ahead>{{ $snapshot['people_ahead'] }}</span> {{ __('queue.ticket.people_ahead_unit') }}</small></div>
            <div><strong data-estimate>{{ $isPaused ? __('queue.join.paused') : \App\Services\WaitEstimateService::formatRange($snapshot['estimate_min'], $snapshot['estimate_max'], true) }}</strong><small>{{ __('queue.join.wait_estimate') }}</small></div>
        </section>
        @if($isPaused)
            <section class="status-guidance" aria-labelledby="paused-title">
                <h2 id="paused-title">{{ __('queue.ticket.paused_title') }}</h2>
                <p class="muted">{{ __('queue.ticket.paused_copy') }}</p>
                @if($operationReason || $operationNote)
                    <p class="operation-reason-copy">@if($operationReason)<strong>{{ __('queue.ticket.operation_reason_prefix', ['reason' => $operationReason->label()]) }}</strong>@endif @if($operationNote){{ $operationNote }}@endif</p>
                @endif
            </section>
        @else
            <section class="status-guidance" aria-labelledby="near-title">
                <h2 id="near-title">{{ $snapshot['near_turn'] ? __('queue.ticket.near_turn_title') : __('queue.ticket.watch_title') }}</h2>
                <p class="muted" id="near-copy">{{ $snapshot['ahead'] === 0 ? __('queue.ticket.next_copy') : __('queue.ticket.watch_copy') }}</p>
            </section>
        @endif
    @elseif($ticket->status === \App\Enums\TicketStatus::Called)
        <section class="arrival-card called-guidance">
            @if($isPaused)
                <span class="eyebrow">{{ __('queue.ticket.called_paused_eyebrow') }}</span>
                <h2>{{ __('queue.ticket.paused_title') }}</h2>
                <p>{{ __('queue.ticket.called_paused_copy') }}</p>
                @if($operationReason || $operationNote)
                    <p class="operation-reason-copy">@if($operationReason)<strong>{{ __('queue.ticket.operation_reason_prefix', ['reason' => $operationReason->label()]) }}</strong>@endif @if($operationNote){{ $operationNote }}@endif</p>
                @endif
            @else
                <h2 data-arrival-heading>{{ $ticket->arrivalWindowExpired() ? __('queue.ticket.called_expired_heading') : __('queue.ticket.called_heading') }}</h2>
            @endif
            @if($ticket->arrival_deadline && $isPaused && $pausedAt)
                @php($remainingSeconds = max(0, (int) ceil($pausedAt->diffInSeconds($ticket->arrival_deadline, false))))
                <div class="deadline-panel">
                    <span>{{ __('queue.ticket.deadline_paused_label') }}</span>
                    <strong>{{ __('queue.ticket.deadline_remaining', ['minutes' => intdiv($remainingSeconds, 60), 'seconds' => $remainingSeconds % 60]) }}</strong>
                </div>
            @elseif($ticket->arrival_deadline && !$isPaused)
                <div class="deadline-panel">
                    <span>{{ __('queue.ticket.deadline_label') }}</span>
                    <strong><time datetime="{{ $ticket->arrival_deadline->toIso8601String() }}">{{ $ticket->arrival_deadline->timezone('Asia/Makassar')->format('H.i') }} WITA</time></strong>
                    @if($deadlineExtended)<small>{{ __('queue.ticket.deadline_extended') }}</small>@endif
                    <p data-deadline="{{ $ticket->arrival_deadline->toIso8601String() }}" role="timer"></p>
                    <p data-deadline-notice class="danger-text" role="status">@if($ticket->arrivalWindowExpired()){{ __('queue.ticket.deadline_expired') }}@elseif($ticket->arrival_deadline->lte(now()->addMinutes(5))){{ __('queue.ticket.deadline_warning') }}@endif</p>
                </div>
            @endif
            @unless($isPaused)
                <p>{!! __('queue.ticket.show_number', ['number' => '<strong>'.e($ticket->displayNumber()).'</strong>']) !!}</p>
                @if(!$ticket->arrival_deadline)
                    <small>{{ __('queue.ticket.ask_staff_deadline') }}</small>
                @endif
            @endunless
        </section>
    @elseif($ticket->status === \App\Enums\TicketStatus::Arrived)
        <section class="arrival-card">
            <span class="eyebrow">{{ __('queue.ticket.arrived_eyebrow') }}</span>
            <h2>{{ __('queue.ticket.arrived_heading') }}</h2>
            <p>{{ $ticket->queue_type === \App\Enums\QueueType::DineIn ? __('queue.ticket.arrived_dine_in') : __('queue.ticket.arrived_takeaway') }}</p>
        </section>
    @elseif($ticket->status === \App\Enums\TicketStatus::Completed)
        <section class="arrival-card terminal-card">
            <span class="eyebrow">{{ __('queue.ticket.completed_eyebrow') }}</span>
            <h2>{{ $ticket->queue_type === \App\Enums\QueueType::DineIn ? __('queue.ticket.completed_heading_dine_in') : __('queue.ticket.completed_heading_takeaway') }}</h2>
            <p>{{ $ticket->queue_type === \App\Enums\QueueType::DineIn ? __('queue.ticket.completed_dine_in') : __('queue.ticket.completed_takeaway') }}</p>
            <a class="button secondary full" href="{{ route('home') }}">{{ __('queue.ticket.back_home') }}</a>
        </section>
    @elseif($ticket->status === \App\Enums\TicketStatus::Skipped)
        <section class="arrival-card terminal-card cancelled-guidance">
            <h2>{{ __('queue.ticket.skipped_heading') }}</h2>
            <p>{{ __('queue.ticket.skipped_copy') }}</p>
            <a class="button full" href="{{ route('home') }}">{{ __('queue.ticket.take_new') }}</a>
        </section>
    @else
        <section class="arrival-card terminal-card cancelled-guidance">
            <span class="eyebrow">{{ __('queue.ticket.inactive_eyebrow') }}</span>
            <h2>{{ $replacement ? __('queue.ticket.switched_heading') : __('queue.ticket.cancelled_heading') }}</h2>
            @if($ticket->cancellation_reason)
                @php($customerReason = \App\Enums\CustomerCancellationReason::tryFrom($ticket->cancellation_reason))
                @php($staffReason = \App\Enums\StaffCancellationReason::tryFrom($ticket->cancellation_reason))
                @if($customerReason || ($staffReason && $staffReason->value !== 'staff'))
                    <p>{{ __('queue.ticket.cancel_reason_prefix', ['reason' => ($customerReason ?? $staffReason)->label()]) }}</p>
                @else
                    <p>{{ __('queue.cancellation_fallbacks.'.$ticket->cancellation_reason) !== 'queue.cancellation_fallbacks.'.$ticket->cancellation_reason ? __('queue.cancellation_fallbacks.'.$ticket->cancellation_reason) : __('queue.cancellation_fallbacks.default') }}</p>
                    @if($ticket->cancellation_reason === 'restaurant_closed' && $operationMode->value === 'closed' && ($operationReason || $operationNote))
                        <p class="operation-reason-copy">@if($operationReason)<strong>{{ __('queue.ticket.operation_reason_prefix', ['reason' => $operationReason->label()]) }}</strong>@endif @if($operationNote){{ $operationNote }}@endif</p>
                    @endif
                @endif
            @endif
            @if($replacement)
                <p>{{ __('queue.ticket.replacement_copy', ['number' => $replacement['ticket']->displayNumber(), 'service' => $replacement['ticket']->queue_type->label()]) }}</p>
                <a class="button full" href="{{ $replacement['url'] }}">{{ __('queue.ticket.open_replacement', ['number' => $replacement['ticket']->displayNumber()]) }}</a>
            @else
                <p>{{ __('queue.ticket.cancelled_copy') }}</p>
                <a class="button full" href="{{ route('home') }}">{{ __('queue.ticket.take_new') }}</a>
            @endif
        </section>
    @endif

    <section class="ticket-card {{ $ticket->status->value }}" aria-label="{{ __('queue.ticket.ticket_aria', ['number' => $ticket->displayNumber()]) }}">
        <span class="ticket-badge">{{ $ticket->status->label() }}</span>
        <p class="eyebrow">{{ __('queue.ticket.ticket_eyebrow', ['service' => $ticket->queue_type->label()]) }}</p>
        <strong class="ticket-number">{{ $ticket->displayNumber() }}</strong>
        <p class="ticket-person">{{ __('queue.ticket.party_summary', ['name' => $ticket->customer_name, 'count' => $ticket->party_size]) }}</p>
        @if($ticket->status === \App\Enums\TicketStatus::Waiting)
            <div class="ticket-bottom">
                <span>{{ __('queue.ticket.latest_called') }}</span>
                <strong data-latest-called>{{ $snapshot['latest_called'] ?? '—' }}</strong>
            </div>
        @endif
    </section>

    @if(in_array($ticket->status, [\App\Enums\TicketStatus::Waiting, \App\Enums\TicketStatus::Called], true))
        <div class="cancel-ticket">
            <a class="button secondary full" href="{{ route('ticket.options', ['token' => $token]) }}" data-open-options>{{ __('queue.ticket.change_or_cancel') }}</a>
        </div>
        <dialog id="ticket-options-dialog" aria-labelledby="ticket-options-title">
            @include('customer.partials.options')
        </dialog>
    @endif

    @unless($isTerminal)
        <div class="ticket-copy">
            <button type="button" class="button secondary full" data-copy-link="current" hidden>{{ __('queue.ticket.copy_link') }}</button>
            <p class="copy-status" data-copy-status role="status" aria-live="polite"></p>
        </div>
    @endunless

    @if($currentStep !== false)
        <ol class="ticket-progress" aria-label="{{ __('queue.ticket.progress_aria') }}">
            @foreach($steps as $value => $label)
                <li class="{{ $loop->index < $currentStep ? 'is-complete' : '' }} {{ $ticket->status->value === $value ? 'is-current' : '' }}" @if($ticket->status->value === $value) aria-current="step" @endif>
                    <span class="progress-dot" aria-hidden="true">{{ $loop->iteration }}</span>
                    <span>{{ $label }}</span>
                </li>
            @endforeach
        </ol>
    @endif

    <p class="ticket-issued">{{ __('queue.ticket.joined_at') }} <time datetime="{{ $ticket->joined_at->toIso8601String() }}">{{ $ticket->joined_at->timezone('Asia/Makassar')->format('d/m/Y · H.i') }} WITA</time></p>

    @unless($ticket->status === \App\Enums\TicketStatus::Skipped)
        <details class="ticket-help">
            <summary>{{ __('queue.ticket.save_access_summary') }}</summary>
            <p>{{ __('queue.ticket.save_access_copy') }}</p>
        </details>
        <noscript><p class="notice">{{ __('queue.ticket.noscript') }}</p></noscript>
    @endunless
</div>
@endsection
