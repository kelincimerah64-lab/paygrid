<?php

namespace App\Services\BotTele;

use App\Models\BotSession;

/**
 * Entry point for one Telegram update: normalize, then route the way the n8n
 * "Event Router" -> "Message Router"/"Message Router1" -> "Switch" chain did.
 */
class BotTeleDispatcher
{
    public function __construct(
        private UpdateNormalizer $normalizer,
        private UpdateRouter $router,
        private SupportFlow $support,
        private TicketFlow $tickets,
        private StaffFlow $staff,
        private TelegramClient $telegram,
        private ChatRequestFlow $chatRequests,
        private CsPoints $csPoints,
        private CsShiftFlow $csShifts,
        private ChatLog $chatLog,
    ) {}

    public function handle(array $update): void
    {
        if (is_array($reaction = $update['message_reaction'] ?? null)) {
            $this->csPoints->recordReaction($reaction);

            return;
        }

        if (is_array($member = $update['my_chat_member'] ?? null)) {
            // Only so a group shows up (in the summary chat's group list) as soon as the bot joins it; a failure here must never stop the bot.
            try {
                $this->chatLog->recordBotAdded($member);
            } catch (\Throwable $exception) {
                report($exception);
            }

            return;
        }

        $u = $this->normalizer->normalize($update);

        match ($u['event_type']) {
            'message' => $this->handleMessage($u),
            'callback' => $this->handleCallback($u),
            default => null,
        };
    }

    private function handleMessage(array $u): void
    {
        // CS first: their check-in must never put them in the technician list.
        $route = preg_match('/^\/*absen(?:@\w+)?$/iD', trim((string) $u['text'])) && CsPoints::isCs($u['user_id'])
            ? 'csabsen'
            : $this->router->messageRoute($u, config('bottele.admin_chat_id'));

        match ($route) {
            'support' => $this->support->showMenu($u),
            'checkticket' => $this->staff->checkTickets(),
            'botcs' => $this->csShifts->tag($u, (int) substr($u['text'], 6, 1)),
            'csabsen' => $this->csShifts->checkIn($u),
            'absen' => $this->staff->checkIn($u),
            'default' => $this->continueConversation($u),
            default => null,
        };

        // Last, so a points failure can never stop a ticket flow.
        $this->csPoints->recordMessage($u);

        // The chat text is only kept for later study, so a failure here must never stop the bot.
        try {
            $this->chatLog->record($u);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /** "GS - Find Session" -> "Switch": a plain message answers whatever the session is waiting for. */
    private function continueConversation(array $u): void
    {
        $session = BotSession::for($u['user_id'], $u['chat_id']);
        $state = (string) $session?->state;
        if (in_array($state, SupportFlow::DESCRIPTION_STATES, true)) {
            $this->support->receiveDescription($u, $session);

            return;
        }

        // WAITING_RESOLUTION and WAITING_IP_APPROVAL_NOTE are dead ends in n8n (nothing ever sets them,
        // and their branches read nodes that never ran), so they are ignored here too.
        match ($state) {
            'WAITING_CREATE_USER_DETAILS' => $this->support->receiveCreateUser($u, $session),
            'WAITING_CS_UPDATE' => $this->tickets->receiveUpdate($u, $session),
            'WAITING_FAILED_REASON' => $this->tickets->receiveFailedReason($u, $session),
            'WAITING_IP_REJECTION_NOTE' => $this->tickets->receiveRejectionNote($u, $session),
            // Nothing is waiting for this message, so it may be a chat with an IP to whitelist.
            default => $this->chatRequests->detect($u),
        };
    }

    private function handleCallback(array $u): void
    {
        $match = $this->router->callbackRoute((string) $u['callback_data']);
        if (! $match) {
            return;
        }

        $ticketId = $match['ticket_id'];

        // Ticket actions return why a click was refused (null otherwise); the rest return nothing.
        $refusal = match ($match['route']) {
            'ticket_dashboard', 'ticket_api', 'ticket_whitelist', 'ticket_other', 'ticket_create_user', 'ticket_reset_key' => $this->support->chooseCategory($u, $match['route']),
            'take' => $this->tickets->take($u, $ticketId),
            'reject' => $this->tickets->reject($u, $ticketId),
            'progress' => $this->tickets->startInvestigation($u, $ticketId),
            'push' => $this->tickets->askPushTarget($u, $ticketId),
            'pushcancel' => $this->tickets->cancelPush($u, $ticketId),
            'pushto' => $this->tickets->pushTo($u, $ticketId),
            'update' => $this->tickets->askUpdate($u, $ticketId),
            'resolve' => $this->tickets->resolve($u, $ticketId),
            'failed' => $this->tickets->askFailedReason($u, $ticketId),
            'picprogress' => $this->tickets->picTakeOver($u, $ticketId),
            'ipapprove' => $this->tickets->approveIp($u, $ticketId),
            'ipreject' => $this->tickets->askRejectionNote($u, $ticketId),
            'ipconfirm' => $this->chatRequests->confirm($u, $ticketId),
            'ipcancel' => $this->chatRequests->cancel($u, $ticketId),
            'emailcreate' => $this->chatRequests->chooseCreateUser($u, $ticketId),
            'emailreset' => $this->chatRequests->chooseResetPassword($u, $ticketId),
        };

        // Without an answer Telegram keeps the button spinning and a refused click looks broken.
        $this->telegram->answerCallbackQuery((string) $u['callback_query_id'], $refusal);
    }
}
