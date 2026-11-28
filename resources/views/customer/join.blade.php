@extends('layout')
@section('title', __('queue.join.title'))
@section('content')
    @php
        $selectedService = is_string(old('queue_type')) ? old('queue_type') : '';
    @endphp
    <div class="registration-heading">
        <div>
            <h1>{{ __('queue.join.heading') }}</h1>
            <p class="lead">{{ __('queue.join.lead') }}</p>
        </div>
        <img class="restaurant-illustration" src="{{ asset('design/restaurant.webp') }}" alt="" width="60" height="60">
    </div>
    <form action="{{ route('queue.join') }}" method="post" data-queue-registration data-registration-poll="{{ route('queue.registration.status') }}">
        @csrf
        @include('partials.queue-selector')
        <section class="queue-snapshot" aria-label="{{ __('queue.join.snapshot_aria') }}" data-queue-preview @unless(isset($registrationStates[$selectedService])) hidden @endunless>
            @foreach($queueTypes as $type)
                @php
                    $snapshot = $snapshots[$type->value];
                    $status = $registrationStates[$type->value]['status'];
                    $estimateLabel = \App\Services\WaitEstimateService::formatRange($snapshot['estimate_min'], $snapshot['estimate_max']);
                @endphp
                <div data-queue-snapshot="{{ $type->value }}" @if($selectedService !== $type->value) hidden @endif>
                    <h2><img src="{{ asset('design/clock.svg') }}" alt=""> {{ __('queue.join.snapshot_title', ['service' => $type->label()]) }}</h2>
                    <div class="snapshot-columns">
                        <div><strong>{{ __('queue.join.waiting_count', ['count' => $snapshot['waiting_count']]) }}</strong><small>{{ __('queue.join.waiting_label') }}{{ $type === \App\Enums\QueueType::DineIn ? __('queue.join.people_suffix', ['count' => $snapshot['people_waiting']]) : '' }}</small></div>
                        <div><strong data-registration-estimate data-open-estimate="{{ $estimateLabel }}">{{ $status === 'paused' ? __('queue.join.paused') : ($status === 'closed' ? __('queue.join.unavailable') : $estimateLabel) }}</strong><small>{{ __('queue.join.wait_estimate') }}</small></div>
                    </div>
                </div>
            @endforeach
        </section>
        @include('partials.fields')
        <button class="button full join-button" data-queue-submit="{{ __('queue.join.submit') }}" data-loading-label="{{ __('queue.join.submit_loading') }}">{{ __('queue.join.submit') }}</button>
    </form>
    <p class="fine-print">{{ __('queue.join.fine_print') }}</p>

    <section class="how-it-works" aria-labelledby="how-title">
        <h2 id="how-title">{{ __('queue.join.how_title') }}</h2>
        <ol>
            <li>{{ __('queue.join.how_1') }}</li>
            <li>{{ __('queue.join.how_2') }}</li>
            <li>{{ __('queue.join.how_3') }}</li>
        </ol>
    </section>
@endsection
