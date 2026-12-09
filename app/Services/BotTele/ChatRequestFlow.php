<?php

namespace App\Services\BotTele;

use App\Models\BotTelegramContact;
use App\Models\BotTicket;
use Illuminate\Support\Collection;

/**
 * Not in n8n: a chat containing a public IP, in a group listed in BOTTELE_REQUEST_CHAT_IDS, becomes an IP Whitelist
 * ticket without /support. The sender confirms it in the group, then it joins the normal approval flow.
 * An email from a registered PIC instead offers Create User or Reset Password. The bot never handles the password.
 *
 * ponytail: a ticket whose sender never confirms stays WAITING_CONFIRMATION; add an expiry job if they pile up.
 */
class ChatRequestFlow extends Flow
{
    public const WAITING_CONFIRMATION = 'WAITING_CONFIRMATION';

    public const EMAIL_REQUEST = 'Email Request';

    /** Telegram's @GroupAnonymousBot: the "from" of every message an anonymous admin sends. */
    public const ANONYMOUS_ADMIN = '1087968824';

    private const IPV4 = '/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])/';

    private const EMAIL = '/[^\s,;:<>()\[\]"\']+@[^\s,;:<>()\[\]"\']+/';

    public function __construct(TelegramClient $telegram, TicketCards $cards, private SupportFlow $support)
    {
        parent::__construct($telegram, $cards);
    }

    /**
     * Words that mark a chat as a whitelist request, agreed with the merchant team. Without one, an IP
     * in the chat (a log line, "server x.x.x.x down") is just conversation and makes no ticket.
     */
    private const WHITELIST_WORDS = '/(?<![a-z])(wl|white\s*-?\s*list\w*|(register|daftar\w*|tambah\w*|add)\s+ip)(?![a-z])/i';

    /** @return list<string> distinct public IPv4 addresses in a whitelist request; private and malformed ones never count */
    public static function extractIps(string $text): array
    {
        if (! preg_match(self::WHITELIST_WORDS, $text)) {
            return [];
        }

        preg_match_all(self::IPV4, $text, $matches);

        return array_values(array_unique(array_filter(
            $matches[0],
            fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false,
        )));
    }

    /** @return list<string> distinct valid addresses */
    public static function extractEmails(string $text): array
    {
        preg_match_all(self::EMAIL, $text, $matches);

        return array_values(array_unique(array_filter(
            array_map(fn (string $email): string => rtrim($email, '.'), $matches[0]),
            fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        )));
    }

    public function detect(array $u): void
    {
        if (! in_array((string) $u['chat_id'], BotTelegramContact::requestChatIds(), true)) {
            return;
        }

        $merchants = BotTelegramContact::merchantsFor($u['user_id'], $u['username'], $u['chat_id']);
        $anonymous = $this->isAnonymous($u);
        // Only the approved list (registered PICs) may ask, so nobody else can get an IP whitelisted. An anonymous
        // admin cannot be checked here; their request waits until a registered PIC confirms it.
        if ($merchants->isEmpty() && ! $anonymous) {
            return;
        }

        $ips = self::extractIps((string) $u['text']);
        // An IP takes priority. An anonymous admin's email has no PIC behind it, so it is ignored.
        $emails = $ips === [] && ! $anonymous ? self::extractEmails((string) $u['text']) : [];
        if ($ips === [] && $emails === []) {
            return;
        }

        // Telegram redelivers an update when the webhook is slow to answer.
        $alreadyTicketed = BotTicket::query()->where('source_chat_id', $u['chat_id'])->where('source_message_id', $u['message_id'])->exists();
        if ($alreadyTicketed) {
            return;
        }

        $ticket = BotTicket::query()->create([
            'ticket_id' => BotTicket::newTicketId(),
            'created_at' => BotTime::nowString(),
            'source_chat_id' => $u['chat_id'],
            'source_chat_title' => $this->nullable($u['chat_title']),
            'source_message_id' => $u['message_id'],
            'requester_user_id' => $this->nullable($u['user_id']),
            'requester_name' => $this->senderName($u),
            'requester_username' => $this->isAnonymous($u) ? null : $this->nullable($u['username']),
            'category' => $ips !== [] ? SupportFlow::IP_WHITELIST : self::EMAIL_REQUEST,
            'description' => $this->description(
                $u,
                $ips !== [] ? 'IP : '.implode(', ', $ips) : 'Email : '.implode(', ', $emails),
                $merchants->isNotEmpty() ? $merchants : BotTelegramContact::merchantsOfGroup($u['chat_id']),
            ),
            'attachment_file_id' => $this->nullable($u['photo_file_id']),
            'has_attachment' => (bool) $u['has_photo'],
            'status' => self::WAITING_CONFIRMATION,
        ]);

        $cardId = $ips !== []
            ? $this->telegram->sendMessage($ticket->source_chat_id, $this->cards->ipRequestConfirmation($ticket), TicketCards::ipRequestKeyboard($ticket->ticket_id))
            : $this->telegram->sendMessage($ticket->source_chat_id, $this->cards->emailRequestConfirmation($ticket), TicketCards::emailRequestKeyboard($ticket->ticket_id));
        $ticket->update(['merchant_message_id' => $cardId]);
    }

    public function confirm(array $u, string $ticketId): ?string
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        if ($refusal = $this->confirmationRefusal($ticket, $u)) {
            return $refusal;
        }

        // The PIC who confirmed an anonymous request becomes its requester, so the ticket names a real, listed person.
        if ((string) $ticket->requester_user_id === self::ANONYMOUS_ADMIN) {
            $ticket->update([
                'requester_user_id' => $u['user_id'],
                'requester_name' => $this->nullable($this->displayName($u)),
                'requester_username' => $this->nullable($u['username']),
                'description' => $ticket->description."\nDikonfirmasi oleh : ".$this->who($u).' (PIC terdaftar; pesan dikirim sebagai admin anonim)',
            ]);
        }

        $this->submitForApproval($ticket);

        return null;
    }

    public function chooseResetPassword(array $u, string $ticketId): ?string
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        if ($refusal = $this->confirmationRefusal($ticket, $u)) {
            return $refusal;
        }

        $ticket->update([
            'category' => SupportFlow::RESET_PASSWORD,
            'description' => $ticket->description."\nCatatan : Password baru dikirim manual, bukan lewat bot.",
        ]);
        $this->submitForApproval($ticket);

        return null;
    }

    /** Create User needs merchant, group and roles, so the existing form takes over and makes the real ticket. */
    public function chooseCreateUser(array $u, string $ticketId): ?string
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        if ($refusal = $this->confirmationRefusal($ticket, $u)) {
            return $refusal;
        }

        $this->support->chooseCategory($u, 'ticket_create_user');
        $this->telegram->deleteMessage($ticket->source_chat_id, $ticket->merchant_message_id);
        $ticket->delete();

        return null;
    }

    private function submitForApproval(BotTicket $ticket): void
    {
        $now = BotTime::nowString();
        $ticket->update(['status' => 'WAITING_APPROVAL', 'approval_status' => 'WAITING_APPROVAL', 'approval_requested_at' => $now, 'updated_at' => $now]);

        $this->telegram->editMessageText($ticket->source_chat_id, $ticket->merchant_message_id, $this->cards->merchantCreated($ticket));
        $approvalId = $this->telegram->sendMessage(config('bottele.ip_approval_chat_id'), $this->cards->ipApprovalRequest($ticket), TicketCards::approvalKeyboard($ticket->ticket_id));
        $ticket->update(['approval_group_message_id' => $approvalId]);
    }

    public function cancel(array $u, string $ticketId): ?string
    {
        $ticket = BotTicket::findByTicketId($ticketId);
        if ($refusal = $this->confirmationRefusal($ticket, $u)) {
            return $refusal;
        }

        $now = BotTime::nowString();
        $ticket->update(['status' => 'REJECTED', 'last_update' => 'Dibatalkan oleh pengirim.', 'completed_at' => $now, 'updated_at' => $now]);
        $this->telegram->deleteMessage($ticket->source_chat_id, $ticket->merchant_message_id);

        return null;
    }

    private function confirmationRefusal(?BotTicket $ticket, array $u): ?string
    {
        if (! $ticket) {
            return 'Tiket tidak ditemukan.';
        }
        if ($ticket->status !== self::WAITING_CONFIRMATION) {
            return 'Request ini sudah diproses.';
        }

        if ((string) $ticket->requester_user_id === (string) $u['user_id']) {
            return null;
        }
        // Nobody knows who sent an anonymous admin's message, but a button click always carries the real user id.
        if ((string) $ticket->requester_user_id === self::ANONYMOUS_ADMIN
            && BotTelegramContact::merchantsFor($u['user_id'], $u['username'], $ticket->source_chat_id)->isNotEmpty()) {
            return null;
        }

        return (string) $ticket->requester_user_id === self::ANONYMOUS_ADMIN
            ? 'Request anonim hanya bisa dikonfirmasi PIC terdaftar.'
            : 'Hanya pengirim request yang bisa mengonfirmasi.';
    }

    private function description(array $u, string $detected, Collection $merchants): string
    {
        $link = $this->messageLink($u);

        return implode("\n", array_filter([
            $detected,
            'Merchant : '.($merchants->isEmpty() ? 'Belum terdaftar, mohon dicek' : $merchants->implode(', ')),
            'Pengirim : '.($this->isAnonymous($u) ? $this->senderName($u) : $this->who($u)),
            $link ? 'Link : '.$link : null,
            'Pesan : '.mb_strimwidth((string) $u['text'], 0, 2000, '…'),
        ]));
    }

    private function who(array $u): string
    {
        return $u['username'] !== '' ? '@'.$u['username'].' (ID '.$u['user_id'].')' : 'ID '.$u['user_id'];
    }

    private function isAnonymous(array $u): bool
    {
        return (string) $u['user_id'] === self::ANONYMOUS_ADMIN;
    }

    /** Telegram hides who an anonymous admin is; their custom admin title is all there is to show. */
    private function senderName(array $u): ?string
    {
        if (! $this->isAnonymous($u)) {
            return $this->nullable($this->displayName($u));
        }

        return ($u['author_signature'] ?? '') !== '' ? 'Admin anonim ('.$u['author_signature'].')' : 'Admin anonim';
    }

    /** Only supergroups (chat id -100…) have t.me/c links, and they open for members of the group only. */
    private function messageLink(array $u): ?string
    {
        $chatId = (string) $u['chat_id'];

        return str_starts_with($chatId, '-100') ? 'https://t.me/c/'.substr($chatId, 4).'/'.$u['message_id'] : null;
    }
}
