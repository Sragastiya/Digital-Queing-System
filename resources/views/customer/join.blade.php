@extends('layout')
@section('title', 'Ambil nomor')
@section('content')
    @php
        $selectedService = is_string(old('queue_type')) ? old('queue_type') : '';
    @endphp
    <div class="registration-heading">
        <div>
            <h1>Ambil nomor antrean</h1>
            <p class="lead">Pilih layanan, lalu isi data kamu.</p>
        </div>
        <img class="restaurant-illustration" src="{{ asset('design/restaurant.webp') }}" alt="" width="60" height="60">
    </div>
    <form action="{{ route('queue.join') }}" method="post" data-queue-registration data-registration-poll="{{ route('queue.registration.status') }}">
        @csrf
        @include('partials.queue-selector')
        <section class="queue-snapshot" aria-label="Kondisi antrean" data-queue-preview @unless(isset($registrationStates[$selectedService])) hidden @endunless>
            @foreach($queueTypes as $type)
                @php
                    $snapshot = $snapshots[$type->value];
                    $status = $registrationStates[$type->value]['status'];
                    $estimateLabel = \App\Services\WaitEstimateService::formatRange($snapshot['estimate_min'], $snapshot['estimate_max']);
                @endphp
                <div data-queue-snapshot="{{ $type->value }}" @if($selectedService !== $type->value) hidden @endif>
                    <h2><img src="{{ asset('design/clock.svg') }}" alt=""> Antrean {{ $type->label() }}</h2>
                    <div class="snapshot-columns">
                        <div><strong>{{ $snapshot['waiting_count'] }} antrean</strong><small>sedang menunggu{{ $type === \App\Enums\QueueType::DineIn ? ' · '.$snapshot['people_waiting'].' orang' : '' }}</small></div>
                        <div><strong data-registration-estimate data-open-estimate="{{ $estimateLabel }}">{{ $status === 'paused' ? 'Dijeda' : ($status === 'closed' ? 'Belum tersedia' : $estimateLabel) }}</strong><small>perkiraan tunggu</small></div>
                    </div>
                </div>
            @endforeach
        </section>
        @include('partials.fields')
        <button class="button full join-button" data-queue-submit="Ambil nomor antrean" data-loading-label="Mengambil nomor…">Ambil nomor antrean</button>
    </form>
    <p class="fine-print">Setiap layanan memiliki antreannya sendiri. Perkiraan dapat berubah mengikuti layanan.</p>

    <section class="how-it-works" aria-labelledby="how-title">
        <h2 id="how-title">Setelah mendapatkan nomor</h2>
        <ol>
            <li>Simpan halaman tiket untuk memantau giliran.</li>
            <li>Tunjukkan nomor kepada staf saat dipanggil.</li>
            <li>Ikuti arahan staf sesuai layanan yang dipilih.</li>
        </ol>
    </section>
@endsection
