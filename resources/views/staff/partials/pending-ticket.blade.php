<article class="pending-ticket {{ $isOverdue ? 'overdue' : '' }}" aria-label="{{ $ticket->displayNumber() }} · {{ $isOverdue ? 'Waktu habis' : $ticket->status->label() }}">
    <div>
        <span class="status-badge {{ $isOverdue ? 'deadline-expired' : $ticket->status->value }}">{{ $isOverdue ? 'Waktu habis' : $ticket->status->label() }}</span>
        <strong class="pending-number">{{ $ticket->displayNumber() }}</strong>
    </div>
    <div class="pending-person">
        <strong>{{ $ticket->customer_name }} · {{ $ticket->party_size }} orang</strong>
        @if($ticket->status === \App\Enums\TicketStatus::Called)
            <small>
                @if($isPaused)
                    Batas hadir dijeda
                @elseif($ticket->arrival_deadline)
                    Batas hadir <time datetime="{{ $ticket->arrival_deadline->toIso8601String() }}">{{ $ticket->arrival_deadline->timezone('Asia/Makassar')->format('H.i') }} WITA</time>
                @else
                    Batas hadir belum tersedia
                @endif
                @if($ticket->deadline_extensions_exists) · Sudah diperpanjang @endif
            </small>
            @if($ticket->called_at)
                <small>Dipanggil <time datetime="{{ $ticket->called_at->toIso8601String() }}">{{ $ticket->called_at->timezone('Asia/Makassar')->format('H.i') }} WITA</time></small>
            @endif
        @else
            <small>Hadir {{ $ticket->arrived_at->timezone('Asia/Makassar')->format('H.i') }} WITA · {{ $queueType === \App\Enums\QueueType::DineIn ? 'arahkan ke meja' : 'ikuti layanan Bawa Pulang' }}</small>
        @endif
    </div>
    <div class="pending-actions">@include('staff.partials.actions', ['compact' => true, 'isOverdue' => $isOverdue])</div>
</article>
