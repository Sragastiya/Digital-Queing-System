<?php

namespace App\Http\Controllers;

use App\Enums\CustomerCancellationReason;
use App\Enums\QueueType;
use App\Enums\TicketStatus;
use App\Http\Middleware\SetCustomerLocale;
use App\Http\Requests\JoinQueueRequest;
use App\Models\QueueSetting;
use App\Models\QueueTicket;
use App\Services\QueueAdmissionService;
use App\Services\QueueService;
use App\Services\WaitEstimateService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CustomerQueueController extends Controller
{
    public function index(WaitEstimateService $estimate, QueueAdmissionService $admissions)
    {
        $settings = QueueSetting::findOrFail(1);
        $snapshots = [];
        foreach (QueueType::cases() as $queueType) {
            $snapshots[$queueType->value] = $estimate->snapshot($queueType, settings: $settings);
        }

        return view('customer.join', [
            'snapshots' => $snapshots, 'queueTypes' => QueueType::cases(), 'operation' => (string) Str::uuid(), 'token' => bin2hex(random_bytes(32)),
            'registrationStates' => $admissions->statuses(),
        ]);
    }

    public function registrationStatus(Request $request, QueueAdmissionService $admissions)
    {
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        return response()->json(['services' => $admissions->statuses()])->header('Cache-Control', 'no-store');
    }

    public function store(JoinQueueRequest $request, QueueService $queue)
    {
        $data = $request->validated();
        $queue->issue($data, $data['access_token'], $data['operation_id']);

        return redirect()->route('ticket.show', ['token' => $data['access_token']]);
    }

    private function find(string $token): QueueTicket
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/', $token), 404);

        return QueueTicket::where('access_token_hash', hash('sha256', $token))->firstOrFail();
    }

    public function show(string $token, WaitEstimateService $estimate, QueueService $queue)
    {
        $ticket = $this->find($token);

        $replacement = null;
        $transfer = $ticket->events()->where('action', 'switch_service')->with('relatedTicket')->first();
        if ($transfer?->relatedTicket) {
            $replacementToken = $queue->transferToken($token, $transfer->operation_id);
            if (hash_equals($transfer->relatedTicket->access_token_hash, hash('sha256', $replacementToken))) {
                $replacement = ['ticket' => $transfer->relatedTicket, 'url' => route('ticket.show', ['token' => $replacementToken])];
            }
        }

        $settings = QueueSetting::findOrFail(1);
        return response()->view('customer.ticket', $this->optionData($ticket, $token, $settings) + [
            'snapshot' => $estimate->snapshot($ticket->queue_type, $ticket, $settings),
            'replacement' => $replacement,
            'deadlineExtended' => $ticket->status === TicketStatus::Called && $ticket->deadlineExtensions()->exists(),
        ])
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    private function optionData(QueueTicket $ticket, string $token, QueueSetting $settings): array
    {
        return ['ticket' => $ticket, 'token' => $token, 'customerReasons' => CustomerCancellationReason::cases(),
            'operationMode' => $settings->operationMode(), 'pausedAt' => $settings->paused_at,
            'operationReason' => $settings->operationReason(), 'operationNote' => $settings->operationNote(),
            'destination' => $ticket->queue_type === QueueType::DineIn ? QueueType::Takeaway : QueueType::DineIn,
            'operations' => ['cancel' => (string) Str::uuid(), 'switch' => (string) Str::uuid(), 'give' => (string) Str::uuid()]];
    }

    public function options(string $token)
    {
        $ticket = $this->find($token);
        if (! in_array($ticket->status, [TicketStatus::Waiting, TicketStatus::Called], true)) {
            return redirect()->route('ticket.show', ['token' => $token])->header('Cache-Control', 'no-store, private');
        }

        return response()->view('customer.options', $this->optionData($ticket, $token, QueueSetting::findOrFail(1)))
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function status(Request $request, string $token, WaitEstimateService $estimate)
    {
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $ticket = $this->find($token);

        $settings = QueueSetting::findOrFail(1);

        $reason = $settings->operationReason();

        return response()->json([
            'queue_type' => $ticket->queue_type->value, 'queue_label' => $ticket->queue_type->label(),
            'status' => $ticket->status->value, 'label' => $ticket->status->label(),
            'deadline' => $ticket->arrival_deadline?->toIso8601String(), 'operation_mode' => $settings->operationMode()->value,
            'operation_reason_code' => $reason?->value, 'operation_reason' => $reason?->label(), 'operation_note' => $settings->operationNote(),
            'paused_at' => $settings->paused_at?->toIso8601String(), 'snapshot' => $estimate->snapshot($ticket->queue_type, $ticket, $settings),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function switchLocale(Request $request)
    {
        $data = $request->validate([
            'locale' => ['required', Rule::in(SetCustomerLocale::SUPPORTED)],
            'redirect_to' => ['nullable', 'string', 'regex:/^\/(?!\/)/'],
        ]);
        $request->session()->put('customer_locale', $data['locale']);

        return isset($data['redirect_to'])
            ? redirect($data['redirect_to'])
            : redirect()->back();
    }

    public function cancel(Request $request, string $token, QueueService $queue)
    {
        $request->validate(['operation_id' => ['required', 'uuid'], 'reason' => ['required', Rule::enum(CustomerCancellationReason::class)]], [
            'reason.required' => __('queue.validation.cancel_reason_required'), 'reason.enum' => __('queue.validation.cancel_reason_enum'),
        ]);
        $queue->transition($this->find($token), 'cancel', $request->string('operation_id')->toString(), null, $request->string('reason')->toString());

        return redirect()->route('ticket.show', ['token' => $token])->with('notice', __('queue.notices.cancelled'));
    }

    public function giveTurn(Request $request, string $token, QueueService $queue)
    {
        $request->validate(['operation_id' => ['required', 'uuid']]);
        $queue->giveTurn($this->find($token), $request->string('operation_id')->toString());

        return redirect()->route('ticket.show', ['token' => $token])->with('notice', __('queue.notices.gave_turn'));
    }

    public function switchService(Request $request, string $token, QueueService $queue)
    {
        $data = $request->validate(['operation_id' => ['required', 'uuid'], 'queue_type' => ['required', Rule::enum(QueueType::class)]], [
            'queue_type.required' => __('queue.validation.switch_service_required'), 'queue_type.enum' => __('queue.validation.switch_service_enum'),
        ]);
        $result = $queue->switchService($this->find($token), $token, QueueType::from($data['queue_type']), $data['operation_id']);

        return redirect()->route('ticket.show', ['token' => $result['token']])
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')
            ->with('notice', __('queue.notices.switched', ['service' => $result['ticket']->queue_type->label()]));
    }
}
