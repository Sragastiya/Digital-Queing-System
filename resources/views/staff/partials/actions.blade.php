<div class="ticket-actions">
    @if((!$callsBlocked && $ticket->status === \App\Enums\TicketStatus::Called) || $ticket->status === \App\Enums\TicketStatus::Arrived)
        @php($next = $ticket->status === \App\Enums\TicketStatus::Called ? 'arrive' : 'complete')
        <form method="post" action="{{ route('staff.transition', [$ticket, $next]) }}">
            @csrf
            <input type="hidden" name="queue_type" value="{{ $ticket->queue_type->value }}">
            <input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}">
            <button class="{{ $compact ? 'button' : 'text-button' }}" data-loading-label="Memperbarui…" aria-label="{{ $next === 'arrive' ? 'Konfirmasi hadir' : 'Tandai selesai' }} {{ $ticket->displayNumber() }}">{{ $next === 'arrive' ? 'Konfirmasi hadir' : 'Tandai selesai' }}</button>
        </form>
    @endif

    @if($isOverdue)
        @unless($ticket->deadline_extensions_exists)
            <form method="post" action="{{ route('staff.transition', [$ticket, 'extend']) }}"
                data-confirm="Perpanjang batas hadir {{ $ticket->displayNumber() }}?"
                data-confirm-kind="change" data-confirm-label="Ya, perpanjang"
                data-confirm-copy="Pelanggan mendapat 15 menit sejak perpanjangan. Batas hadir hanya dapat diperpanjang satu kali.">
                @csrf
                <input type="hidden" name="queue_type" value="{{ $ticket->queue_type->value }}">
                <input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}">
                <button class="{{ $compact ? 'button secondary' : 'text-button' }}" data-loading-label="Memperpanjang…" aria-label="Perpanjang 15 menit untuk {{ $ticket->displayNumber() }}">Perpanjang 15 menit</button>
            </form>
        @endunless
        <form method="post" action="{{ route('staff.transition', [$ticket, 'skip']) }}"
            data-confirm="Lewati {{ $ticket->displayNumber() }} · {{ $ticket->queue_type->label() }}?"
            data-confirm-kind="skip" data-confirm-label="Ya, lewati"
            data-confirm-copy="Pelanggan harus mengambil nomor baru untuk kembali ke antrean.">
            @csrf
            <input type="hidden" name="queue_type" value="{{ $ticket->queue_type->value }}">
            <input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}">
            <button class="{{ $compact ? 'button danger pending-skip' : 'text-button danger-text' }}" data-loading-label="Melewati…" aria-label="Lewati {{ $ticket->displayNumber() }}">Lewati</button>
        </form>
    @endif

    @if(!$ticket->status->isTerminal())
        <form method="post" action="{{ route('staff.transition', [$ticket, 'cancel']) }}" data-confirm="Batalkan {{ $ticket->displayNumber() }} · {{ $ticket->queue_type->label() }}?" class="cancellation-action">
            @csrf
            <input type="hidden" name="queue_type" value="{{ $ticket->queue_type->value }}">
            <input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}">
            <label class="sr-only" for="reason-{{ $compact ? 'pending' : 'table' }}-{{ $ticket->id }}">Alasan pembatalan {{ $ticket->displayNumber() }}</label>
            <select name="reason" id="reason-{{ $compact ? 'pending' : 'table' }}-{{ $ticket->id }}" required>
                <option value="">Pilih alasan</option>
                @foreach(\App\Enums\StaffCancellationReason::cases() as $reason)
                    @if($reason->value !== 'staff')
                        <option value="{{ $reason->value }}">{{ $reason->label() }}</option>
                    @endif
                @endforeach
            </select>
            <button class="text-button danger-text" data-loading-label="Membatalkan…" aria-label="Batalkan {{ $ticket->displayNumber() }}">Batalkan</button>
        </form>
    @elseif($compact)
        <span class="muted">Tidak ada tindakan lanjutan</span>
    @endif
</div>
