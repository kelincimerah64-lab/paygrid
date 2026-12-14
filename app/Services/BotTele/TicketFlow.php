<?php

namespace App\Services\BotTele;

use App\Models\BotAttendance;
use App\Models\BotSession;
use App\Models\BotTelegramContact;
use App\Models\BotTicket;
use Illuminate\Support\Collection;

/**
 * Technician side of a ticket's life: take, start investigation, send update,
 * resolve, failed, PIC takeover, and the IP Whitelist approve/reject gate.
 * Each method names the n8n nodes it replaces. Telegram edits run in the same
 * order as n8n because several of them target the same message.
 */
class TicketFlow extends Flow
{
    public function __construct(TelegramClient $telegram, TicketCards $cards, private SlaCalculator $sla)
    {
        parent::__construct($telegram, $cards);
    }

    /** "Extract Ticket ID" -> "IF Ticket Still Open" -> "GS - Update Ticket Assigned" */
    public function take(array $u, string $ticketId): void
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        if (! $ticket) {
            return;
        }

        $now = BotTime::nowString();
        // Conditional update so two technicians clicking at once cannot both win.
        $taken = BotTicket::query()->where('ticket_id', $ticketId)->where('status', 'OPEN')->update([
            'status' => 'ASSIGNED',
            'assigned_user_id' => $u['user_id'],
            'assigned_name' => $this->displayName($u),
            'assigned_at' => $now,
            'updated_at' => $now,
        ]);

        $ticket->refresh();

        if (! $taken) {
            // The first click took it, but its card edits never reached Telegram (a timeout), so the card still says
            // Take Ticket. Bring the clicked card and the merchant card up to ASSIGNED; the PIC then sees Start.
            if ($ticket->status === 'ASSIGNED') {
                $this->telegram->editMessageText($u['chat_id'], $u['message_id'], $this->cards->techAssigned($ticket), TicketCards::startKeyboard($ticketId, $this->isLeader($ticket->assigned_user_id)));
                $this->telegram->editMessageText($ticket->source_chat_id, $ticket->merchant_message_id, $this->cards->merchantAssigned($ticket));
                if ($this->isAssignedTo($ticket, $u)) {
                    return;
                }
            }
            $this->telegram->sendMessage($u['chat_id'], $this->cards->alreadyTaken($ticket), html: false);

            return;
        }

        $this->telegram->editMessageText($u['chat_id'], $u['message_id'], $this->cards->techAssigned($ticket), TicketCards::startKeyboard($ticketId, $this->isLeader($ticket->assigned_user_id)));
        $this->telegram->editMessageText($ticket->source_chat_id, $ticket->merchant_message_id, $this->cards->merchantAssigned($ticket));

        // "Prepare Delete OPEN Reminders": drop every reminder card except the one that was clicked.
        foreach ($this->reminderIds($ticket) as $messageId) {
            if ($messageId !== (int) $u['message_id']) {
                $this->telegram->deleteMessage($u['chat_id'], $messageId);
            }
        }
    }

    /** Not in n8n: the leader, who took a ticket, shows the technicians on shift to hand it to. */
    public function askPushTarget(array $u, string $ticketId): ?string
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        if ($refusal = $this->pushRefusal($ticket, $u)) {
            return $refusal;
        }

        $this->telegram->editMessageText($u['chat_id'], $u['message_id'], $this->cards->techAssigned($ticket), TicketCards::pushKeyboard($ticketId, $this->freeTechnicians($u['user_id'])));

        return null;
    }

    public function cancelPush(array $u, string $ticketId): ?string
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        if ($refusal = $this->pushRefusal($ticket, $u)) {
            return $refusal;
        }

        $this->telegram->editMessageText($u['chat_id'], $u['message_id'], $this->cards->techAssigned($ticket), TicketCards::startKeyboard($ticketId, true));

        return null;
    }

    /** $payload is "<technician user id>_<ticket id>". The ticket moves to that technician, still ASSIGNED. */
    public function pushTo(array $u, string $payload): ?string
    {
        [$techId, $ticketId] = array_pad(explode('_', $payload, 2), 2, '');
        $ticket = BotTicket::findByTicketId($ticketId);
        if ($refusal = $this->pushRefusal($ticket, $u)) {
            return $refusal;
        }

        $tech = $this->freeTechnicians($u['user_id'])->firstWhere('user_id', $techId);
        if (! $tech) {
            return 'Staff itu sedang tidak tersedia (belum absen atau sudah pegang tiket lain).';
        }

        $now = BotTime::nowString();
        $fromName = (string) $ticket->assigned_name;
        $ticket->update(['assigned_user_id' => $tech->user_id, 'assigned_name' => $tech->name, 'assigned_at' => $now, 'updated_at' => $now]);
        $this->releaseTechnician($u['user_id']);
        $tech->update(['active_ticket_id' => $ticketId, 'updated_at' => $now]);

        $this->telegram->editMessageText($u['chat_id'], $u['message_id'], $this->cards->techAssigned($ticket), TicketCards::startKeyboard($ticketId));
        $this->telegram->editMessageText($ticket->source_chat_id, $ticket->merchant_message_id, $this->cards->merchantAssigned($ticket));
        $this->telegram->sendMessage($this->techChatId(), $this->cards->pushed($ticket, $fromName));

        return null;
    }

    private function isLeader(mixed $userId): bool
    {
        $leaderId = config('bottele.leader_user_id');

        return $leaderId !== null && $leaderId !== '' && (string) $leaderId === (string) $userId;
    }

    private function pushRefusal(?BotTicket $ticket, array $u): ?string
    {
        if (! $this->isLeader($u['user_id'])) {
            return 'Hanya leader yang bisa push tiket.';
        }

        return $this->refusal($ticket, $u, 'ASSIGNED');
    }

    /** @return Collection<int, BotAttendance> technicians on shift with no ticket in hand, the leader excluded */
    private function freeTechnicians(mixed $exceptUserId): Collection
    {
        $now = BotTime::now();

        return BotAttendance::query()->where('status', 'HADIR')->where('user_id', '!=', $exceptUserId)->orderBy('id')->get()
            ->filter(fn (BotAttendance $tech): bool => trim((string) $tech->active_ticket_id) === ''
                && ($expiresAt = BotTime::parse($tech->expires_at)) && $expiresAt->greaterThan($now))
            ->values();
    }

    /**
     * Not in n8n: drops an OPEN ticket (spam, duplicate, test). Every card of it is deleted from Telegram,
     * while the row stays in the database as REJECTED for the log.
     */
    public function reject(array $u, string $ticketId): void
    {
        $now = BotTime::nowString();
        // Same conditional update as take(), so a ticket cannot be rejected and taken at once.
        $rejected = BotTicket::query()->where('ticket_id', $ticketId)->where('status', 'OPEN')->update([
            'status' => 'REJECTED',
            'last_update' => 'Rejected by '.$this->displayName($u),
            'completed_at' => $now,
            'updated_at' => $now,
        ]);

        $ticket = BotTicket::findByTicketId($ticketId);
        if (! $rejected || ! $ticket) {
            return;
        }

        $this->telegram->deleteMessage($u['chat_id'], $u['message_id']);
        $this->deleteCards($ticket, [(int) $u['message_id']]);
    }

    /**
     * Every message a rejected ticket left behind: tech group card, reminders and screenshot, merchant card and
     * screenshot, approval card. Shared by each way of rejecting, so no card keeps showing its buttons.
     *
     * @param  list<int>  $alreadyDeleted  tech group messages the caller removed itself
     */
    public function deleteCards(BotTicket $ticket, array $alreadyDeleted = []): void
    {
        foreach (array_diff(array_unique(array_filter([(int) $ticket->cs_group_message_id, ...$this->reminderIds($ticket)])), $alreadyDeleted) as $messageId) {
            $this->telegram->deleteMessage($this->techChatId(), $messageId);
        }
        $this->telegram->deleteMessage($this->techChatId(), $ticket->tech_photo_message_id);
        $this->telegram->deleteMessage($ticket->source_chat_id, $ticket->merchant_message_id);
        $this->telegram->deleteMessage($ticket->source_chat_id, $ticket->merchant_photo_message_id);
        // Tickets from the web hold a WhatsApp poll id here instead of a Telegram message id.
        if (is_numeric($ticket->approval_group_message_id)) {
            $this->telegram->deleteMessage(config('bottele.ip_approval_chat_id'), (int) $ticket->approval_group_message_id);
        }
    }

    /** "Extract Progress Ticket ID" -> "Status ASSIGNED" -> "IF - Correct Assigned CS" -> "GS - Update ON_PROGRESS" */
    public function startInvestigation(array $u, string $ticketId): ?string
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        // The first click already started it, but its card edit never reached Telegram (a timeout), so the card still
        // shows Start Investigation. Give the PIC the Update/Resolve/Failed buttons back instead of a dead-end popup.
        if ($ticket && $ticket->status === 'ON_PROGRESS' && $this->isAssignedTo($ticket, $u)) {
            $this->telegram->editMessageText($u['chat_id'], $u['message_id'], $this->cards->merchantProgress($ticket), TicketCards::actionKeyboard($ticketId));

            return null;
        }
        if ($refusal = $this->refusal($ticket, $u, 'ASSIGNED')) {
            return $refusal;
        }

        $now = BotTime::nowString();
        // n8n rewrites assigned_at here too, so investigation_lag ends up ~0 — kept for parity (see docs).
        $ticket->update(['status' => 'ON_PROGRESS', 'assigned_at' => $now, 'started_at' => $now, 'updated_at' => $now]);

        // n8n edited the clicked card twice and blanked the group card's buttons before putting them back. When the
        // click came from the group card itself, those were three quick edits of one message: Telegram answered the
        // last one with 429 and the card was left without buttons. Each card is now edited once, to its final state.
        $clickedGroupCard = (string) $u['chat_id'] === (string) $this->techChatId() && (string) $u['message_id'] === (string) $ticket->cs_group_message_id;
        if (! $clickedGroupCard) {
            $this->telegram->editMessageText($this->techChatId(), $ticket->cs_group_message_id, $this->cards->techProgressGroup($ticket), []);
        }
        $this->telegram->editMessageText($ticket->source_chat_id, $ticket->merchant_message_id, $this->cards->merchantProgress($ticket));
        $this->telegram->editMessageText($u['chat_id'], $u['message_id'], $this->cards->merchantProgress($ticket), TicketCards::actionKeyboard($ticketId));

        return null;
    }

    /** "Extract Update Ticket ID" -> "SET - CS Update Session" -> "TG - Notify Merchant ON_PROGRESS1" */
    public function askUpdate(array $u, string $ticketId): ?string
    {
        return $this->askForText($u, $ticketId, 'WAITING_CS_UPDATE', 'CS_UPDATE', fn (BotTicket $t): string => $this->cards->updatePrompt($t));
    }

    /** "Build CS Update" -> update last_update -> refresh the three cards. */
    public function receiveUpdate(array $u, BotSession $session): void
    {
        $ticket = BotTicket::findByTicketId((string) $session->temp_ticket_id);
        if (! $ticket) {
            return;
        }

        $text = (string) $u['text'];
        $ticket->update(['last_update' => $text, 'updated_at' => BotTime::nowString()]);

        $this->telegram->editMessageText($this->techChatId(), $ticket->cs_group_message_id, $this->cards->techUpdate($ticket, $text), TicketCards::actionKeyboard($ticket->ticket_id));
        // n8n sent this edit to the tech chat with the merchant's message id, so it never landed; fixed to the merchant chat.
        $this->telegram->editMessageText($ticket->source_chat_id, $ticket->merchant_message_id, $this->cards->merchantUpdate($ticket, $text));
        $session->delete();
        $this->telegram->editMessageText($session->resolve_chat_id, $session->resolve_message_id, $this->cards->clickedUpdate($ticket, $text), TicketCards::actionKeyboard($ticket->ticket_id));
        $this->deletePromptAndReply($u, $session);
    }

    /** "Extract Resolve Ticket ID" -> "ON_PROGRESS" -> "IF - Resolve By Assigned CS" -> "Build Direct Resolution" */
    public function resolve(array $u, string $ticketId): ?string
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        if ($refusal = $this->refusal($ticket, $u, 'ON_PROGRESS')) {
            return $refusal;
        }

        $now = BotTime::nowString();
        $ticket->update([
            'status' => 'RESOLVED',
            'last_update' => null,
            'completed_at' => $now,
            'updated_at' => $now,
            ...$this->sla->calculate($ticket->created_at, $ticket->assigned_at, $ticket->started_at, $now),
        ]);
        $this->releaseTechnician($ticket->assigned_user_id);

        $this->telegram->editMessageText($u['chat_id'], $u['message_id'], $this->cards->techResolved($ticket), []);
        $this->telegram->editMessageText($ticket->source_chat_id, $ticket->merchant_message_id, $this->cards->merchantResolved($ticket));

        // The bot never handles the password: this tells the person who sends it by hand that it is time.
        if ($ticket->category === SupportFlow::RESET_PASSWORD) {
            foreach (BotTelegramContact::notifyChatIds('bottele.password_sender_chat_ids') as $passwordSender) {
                $this->telegram->sendMessage($passwordSender, $this->cards->passwordReadyToSend($ticket));
            }
        }

        return null;
    }

    /** "Extract Failed Ticket ID" -> "SET - Failed Session" -> "TG - Notify Merchant SOLVE1" */
    public function askFailedReason(array $u, string $ticketId): ?string
    {
        return $this->askForText($u, $ticketId, 'WAITING_FAILED_REASON', 'FAILED', fn (BotTicket $t): string => $this->cards->failedPrompt($t));
    }

    /** "Build Failed Result" -> "Calculate SLA1" -> "GS - Mark RESOLVED1" (which really sets FAILED). */
    public function receiveFailedReason(array $u, BotSession $session): void
    {
        $ticket = BotTicket::findByTicketId((string) $session->temp_ticket_id);
        if (! $ticket) {
            return;
        }

        $reason = (string) $u['text'];
        $now = BotTime::nowString();
        // n8n wrote completed_at into total_resolution_minutes here; the computed seconds are stored instead.
        $ticket->update([
            'status' => 'FAILED',
            'last_update' => $reason,
            'completed_at' => $now,
            'updated_at' => $now,
            ...$this->sla->calculate($ticket->created_at, $ticket->assigned_at, $ticket->started_at, $now),
        ]);
        $this->releaseTechnician($ticket->assigned_user_id);

        $this->telegram->editMessageText($this->techChatId(), $ticket->cs_group_message_id, $this->cards->techFailed($ticket, $reason), []);
        $this->telegram->editMessageText($ticket->source_chat_id, $ticket->merchant_message_id, $this->cards->merchantFailed($ticket, $reason));
        $session->delete();
        $this->telegram->editMessageText($session->resolve_chat_id, $session->resolve_message_id, $this->cards->clickedFailed($ticket, $reason), []);
        $this->deletePromptAndReply($u, $session);
    }

    /** "Extract PIC Progress Ticket ID" -> "IF - PIC Can Take Over?" -> "GS - PIC Take Over Ticket" */
    public function picTakeOver(array $u, string $ticketId): ?string
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        $canTakeOver = $ticket
            && strtoupper((string) $ticket->status) === 'ASSIGNED'
            && strtoupper((string) $ticket->assignment_type) === 'AUTO'
            && $ticket->escalated === true
            && trim((string) $ticket->started_at) === '';

        if (! $canTakeOver) {
            return $ticket ? 'Tiket ini sudah tidak bisa diambil alih (status '.$ticket->status.').' : 'Tiket tidak ditemukan.';
        }

        $previousTechnician = $ticket->assigned_user_id;
        $now = BotTime::nowString();
        $ticket->update([
            'status' => 'ON_PROGRESS',
            'assigned_user_id' => $u['user_id'],
            'assigned_name' => $this->displayName($u),
            'started_at' => $now,
            'updated_at' => $now,
            'last_update' => 'Investigation started by PIC.',
        ]);
        $this->releaseTechnician($previousTechnician);

        $this->telegram->editMessageText($u['chat_id'], $u['message_id'], $this->cards->picClicked($ticket), TicketCards::actionKeyboard($ticketId));
        $this->telegram->editMessageText($this->techChatId(), $ticket->cs_group_message_id, $this->cards->picGroup($ticket), []);
        $this->telegram->editMessageText($ticket->source_chat_id, $ticket->merchant_message_id, $this->cards->picMerchant($ticket));

        return null;
    }

    /** "Extract IP Approval Ticket ID" -> "IF - IP Still Waiting Approval?" -> "Build Direct IP Approval" */
    public function approveIp(array $u, string $ticketId): void
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        if (! $ticket || ! $this->awaitingApproval($ticket)) {
            return;
        }

        $now = BotTime::nowString();
        $ticket->update([
            'status' => 'OPEN',
            'approval_status' => 'APPROVED',
            'approval_by_user_id' => $u['user_id'],
            'approval_by_name' => $this->displayName($u),
            'approval_note' => null,
            'approval_completed_at' => $now,
            'updated_at' => $now,
        ]);

        $this->telegram->editMessageText($u['chat_id'], $u['message_id'], $this->cards->ipApprovedApprovalCard($ticket), []);
        $this->telegram->editMessageText($ticket->source_chat_id, $ticket->merchant_message_id, $this->cards->ipApprovedMerchant($ticket));

        $this->pushApprovedToTech($ticket);
    }

    /**
     * "TG - Push Approved IP Ticket" + save cs_group_message_id: an approved IP Whitelist ticket joins
     * the normal queue with a Take button. Shared by the Telegram Approve button and the WAHA poll vote.
     */
    public function pushApprovedToTech(BotTicket $ticket): void
    {
        $techMessageId = $this->telegram->sendMessage($this->techChatId(), $this->cards->ipApprovedTech($ticket), TicketCards::takeKeyboard($ticket->ticket_id));
        $ticket->update(['cs_group_message_id' => $techMessageId]);
    }

    /** "Extract IP Reject Ticket ID" -> "SET - IP Rejection Session" -> "TG - Ask IP Rejection Note" */
    public function askRejectionNote(array $u, string $ticketId): void
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        if (! $ticket || ! $this->awaitingApproval($ticket)) {
            return;
        }

        $session = $this->rememberPending($u, $ticket, 'WAITING_IP_REJECTION_NOTE', $ticket->category);
        $promptId = $this->telegram->sendMessage($u['chat_id'], $this->cards->rejectionPrompt($ticket));
        $session->update(['support_prompt_message_id' => $promptId]);
    }

    /** "Build IP Rejection Result" -> "IF - IP Ticket Still Waiting For Rejection" -> "GS - Reject IP Ticket" */
    public function receiveRejectionNote(array $u, BotSession $session): void
    {
        $ticket = BotTicket::findByTicketId((string) $session->temp_ticket_id);
        if (! $ticket || ! $this->awaitingApproval($ticket)) {
            return;
        }

        $now = BotTime::nowString();
        $ticket->update([
            'status' => 'REJECTED',
            'approval_status' => 'REJECTED',
            'approval_by_user_id' => $u['user_id'],
            'approval_by_name' => $this->displayName($u),
            'approval_note' => (string) $u['text'],
            'approval_completed_at' => $now,
            'updated_at' => $now,
        ]);

        // The note stays in approval_note; nothing about the rejected ticket stays in Telegram.
        $this->deleteCards($ticket);
        $session->delete();
        $this->deletePromptAndReply($u, $session);
    }

    /** Shared by Send Update and Failed: only the assigned technician of an ON_PROGRESS ticket gets the prompt. */
    private function askForText(array $u, string $ticketId, string $state, string $category, \Closure $prompt): ?string
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        if ($refusal = $this->refusal($ticket, $u, 'ON_PROGRESS')) {
            return $refusal;
        }

        $session = $this->rememberPending($u, $ticket, $state, $category);
        $promptId = $this->telegram->sendMessage($u['chat_id'], $prompt($ticket));
        // Kept so the prompt can be deleted with the technician's reply, leaving only the ticket card.
        $session->update(['support_prompt_message_id' => $promptId]);

        return null;
    }

    /** Clears the "please type ..." prompt and the technician's reply once the answer is handled. */
    private function deletePromptAndReply(array $u, BotSession $session): void
    {
        $this->telegram->deleteMessage($u['chat_id'], $session->support_prompt_message_id);
        $this->telegram->deleteMessage($u['chat_id'], $u['message_id']);
    }

    /** The next text this user sends in this chat answers the prompt; resolve_* points at the clicked card. */
    private function rememberPending(array $u, BotTicket $ticket, string $state, string $category): BotSession
    {
        return BotSession::upsertFor($u['user_id'], $u['chat_id'], [
            'state' => $state,
            'category' => $category,
            'temp_ticket_id' => $ticket->ticket_id,
            'resolve_chat_id' => $this->nullable($u['chat_id']),
            'resolve_message_id' => $this->nullable($u['message_id']),
            'updated_at' => BotTime::nowString(),
        ]);
    }

    private function awaitingApproval(BotTicket $ticket): bool
    {
        return $ticket->status === 'WAITING_APPROVAL' && $ticket->approval_status === 'WAITING_APPROVAL';
    }
}
