<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Provisioning\Application\ChangeAdminArianetIpv4;
use App\Modules\Provisioning\Application\CoordinateAdminArianetIpv4;
use App\Modules\Provisioning\Jobs\ContinueArianetIpv4ChangeJob;
use App\Support\CriticalOperationLog;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/** Root-only status and continuation for the single ARI-03 IPv4 flow. */
final readonly class AdminArianetIpv4CoordinationUi
{
    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private CoordinateAdminArianetIpv4 $coordination,
        private ChangeAdminArianetIpv4 $changes,
        private MenuRenderer $menus,
    ) {}

    public function show(Nutgram $bot, string $rawId, string $rawPage): void
    {
        $resolved = $this->actorAndIds($bot, $rawId, $rawPage);
        if ($resolved === null) {
            return;
        }
        [$actor, $id, $page] = $resolved;
        $buttons = self::back($id, $page);

        try {
            $state = $this->coordination->status($actor, $id);
            $operation = $this->changes->status($actor, $id);
        } catch (Throwable) {
            $this->render($bot, 'دریافت وضعیت تعویض IP ممکن نیست.', $buttons);

            return;
        }

        if ($state === null) {
            $message = 'هماهنگی نود و دامنه‌ها هنوز آماده نشده است.';
            if (in_array($operation['status'] ?? null, ['accepted', 'awaiting_coordination'], true)
                && ($operation['automatic'] ?? false) === true) {
                $message = "IP سرور تغییر کرده است.\nهماهنگی IP نود و رکوردهای DNS با همان تأیید قبلی ادامه می‌یابد.";
                if (($operation['owner'] ?? false) && $this->coordination->enabled()) {
                    $buttons->addRow(InlineKeyboardButton::make(
                        '🔄 ادامه تعویض IP',
                        callback_data: 'ari7:continue:'.$id.':'.$page.':'.$operation['id'],
                    ));
                }
            } elseif (($operation['recoverable'] ?? false) === true) {
                $message = 'IP سرور تغییر کرده است. برای تکمیل هماهنگی نود و دامنه‌ها، پیش‌نمایش بازیابی را بررسی کنید.';
            } elseif (($operation['status'] ?? null) === 'awaiting_coordination') {
                $message = 'این عملیات قدیمی قابل ادامه نیست. ابتدا نتیجه تغییرات قبلی را بررسی کنید.';
            } else {
                $message .= "\nابتدا نتیجه تغییر IP در آریاسرویس باید تأیید شود.";
            }

            if (($operation['recoverable'] ?? false) === true
                && ($operation['owner'] ?? false) && $this->coordination->enabled()) {
                $buttons->addRow(InlineKeyboardButton::make(
                    '🔎 پیش‌نمایش تکمیل هماهنگی',
                    callback_data: 'ari7:recover:'.$id.':'.$page.':'.$operation['id'],
                    style: ButtonStyle::PRIMARY,
                ));
            }

            if (is_string($operation['newIpv4'] ?? null)) {
                $message .= NetworkIpWarning::suffix($operation['newIpv4']);
            }
            $this->render($bot, $message, $buttons);

            return;
        }

        $stages = [
            'ready' => 'آماده اجرا',
            'applying' => 'در حال اجرا',
            'completed' => 'تکمیل‌شده',
            'historical_reviewed' => 'نتیجه مرحله قدیمی بررسی شد',
            'superseded' => 'عملیات قدیمی بسته شد',
        ];
        $stage = $stages[$state['stage']] ?? 'نیازمند بررسی نتیجه';
        $rows = self::row('وضعیت', $stage)
            .self::row('IPv4 قبلی', $state['oldIp'])
            .self::row('IPv4 جدید', $state['newIp'])
            .self::row('نود', $state['node']);
        $plain = "<b>⚙️ تعویض IP و اتصال‌ها</b>\n\n"
            .'وضعیت: '.TelegramUi::escape($stage)
            ."\nIP قبلی: ".TelegramUi::escape($state['oldIp'])
            ."\nIP جدید: ".TelegramUi::escape($state['newIp']);

        foreach ($state['steps'] as $index => $step) {
            $kind = $step['kind'] === 'node' ? '🖥 IP مدیریتی نود' : '🌐 رکورد DNS';
            $status = match ($step['state']) {
                'verified' => '✅ تأیید شد',
                'uncertain' => '⚠️ نیازمند بررسی نتیجه',
                default => 'در انتظار اجرا',
            };
            if (($state['historicalReviewedStep'] ?? null) === $index) {
                $status = 'آدرس مشاهده شد؛ نتیجه قبلی نامشخص';
            }
            $rows .= self::row(($index + 1).'. '.$kind.' · '.$step['name'], $status);
            $plain .= "\n".TelegramUi::escape($kind.' · '.$step['name']).': '.TelegramUi::escape($status);
        }

        $buttons = InlineKeyboardMarkup::make();
        $index = $state['next'];
        if (in_array($state['stage'], ['ready', 'applying'], true) && $state['owner'] && $index !== null && $state['steps'][$index]['state'] === 'ready'
            && $this->coordination->enabled()) {
            $buttons->addRow(InlineKeyboardButton::make(
                '🔄 اجرای خودکار مراحل',
                callback_data: 'ari7:continue:'.$id.':'.$page.':'.$state['operationId'],
            ));
        } elseif ($state['stage'] === 'applying' && $state['owner'] && $index !== null && $state['steps'][$index]['state'] === 'uncertain'
            && $this->coordination->readEnabled()) {
            $buttons->addRow(InlineKeyboardButton::make(
                '🔎 بررسی نتیجه (بدون تکرار)',
                callback_data: 'ari7:reconcile:'.$id.':'.$page.':'.$state['operationId'],
            ));
        }

        $buttons->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی وضعیت',
            callback_data: 'ari7:status:'.$id.':'.$page))
            ->addRow(InlineKeyboardButton::make('◀️ بررسی اتصال‌ها',
                callback_data: 'ari6:impact:'.$id.':'.$page));

        $notice = 'پس از تأیید IP نود و رکوردهای DNS، عملیات خودکار تکمیل می‌شود. '
            .'در نتیجه نامشخص، فقط وضعیت همان مرحله خوانده می‌شود و درخواست تکرار نخواهد شد.';
        if (in_array($state['stage'], ['historical_reviewed', 'superseded'], true)) {
            $notice = 'این عملیات دیگر اجرا نمی‌شود. نتیجه مشاهده‌شده، موفقیت درخواست قبلی یا تخصیص آی‌پی را ثابت نمی‌کند. رزرو قدیمی فقط با تأیید مالکیت سرور فعلی آزاد می‌شود.';
        }
        $failure = $state['lastFailure'] ?? null;
        if (is_array($failure)) {
            $reason = CriticalOperationLog::REASONS[$failure['reason_code'] ?? ''] ?? 'نیازمند بررسی';
            $rows .= self::row('علت آخرین توقف', $reason);
            $plain .= "\nعلت آخرین توقف: ".TelegramUi::escape($reason);
            $buttons->addRow(InlineKeyboardButton::make('گزارش‌های سیستم', callback_data: 'syslog:list:all:1'));
        }
        $history = $state['priorIpHistory'] ?? null;
        if (is_array($history)) {
            $notice .= "\n\n".NetworkIpWarning::format($history);
        }
        $rich = '<h2>⚙️ تعویض IP و اتصال‌ها</h2>'
            .'<table bordered striped compact>'.$rows.'</table>'
            .'<footer>'.TelegramUi::escape($notice).'</footer>';
        $this->render($bot, $plain."\n\n".TelegramUi::escape($notice), $buttons, $rich);
    }

    public function act(
        Nutgram $bot,
        string $action,
        string $rawId,
        string $rawPage,
        ?string $rawOperationId = null,
    ): void {
        $resolved = $this->actorAndIds($bot, $rawId, $rawPage);
        if ($resolved === null) {
            return;
        }
        [$actor, $id, $page] = $resolved;
        $operationId = self::positive($rawOperationId ?? '', PHP_INT_MAX);
        if ($operationId === null || ! in_array($action, ['continue', 'reconcile', 'recover'], true)) {
            $this->render($bot, 'این دکمه قدیمی یا نامعتبر است؛ وضعیت را تازه‌سازی کنید.',
                InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
                    '🔄 تازه‌سازی وضعیت', callback_data: 'ari7:status:'.$id.':'.$page)));

            return;
        }

        try {
            if ($action === 'recover') {
                $this->showRecovery($bot, $actor, $id, $page, $operationId);

                return;
            }
            if ($action !== 'reconcile' || $this->coordination->reconcile($actor, $id, $operationId)) {
                $this->resumeAutomatic($actor, $id, $operationId);
            }
        } catch (Throwable $exception) {
            if ($action === 'reconcile' && ! CriticalOperationLog::expected($exception)) {
                CriticalOperationLog::failure('ipv4_change', 'reconcile', [
                    'operation_id' => $operationId, 'server_id' => $id,
                ], $exception);
            }
            $this->render($bot, 'عملیات ادامه نیافت. وضعیت ثبت‌شده را بررسی کنید؛ درخواست تغییر را تکرار نکنید.',
                InlineKeyboardMarkup::make()
                    ->addRow(InlineKeyboardButton::make('📋 مشاهده وضعیت',
                        callback_data: 'ari7:status:'.$id.':'.$page))
                    ->addRow(InlineKeyboardButton::make('◀️ بررسی اتصال‌ها',
                        callback_data: 'ari6:impact:'.$id.':'.$page)));

            return;
        }

        $this->show($bot, $rawId, $rawPage);
    }

    private function showRecovery(Nutgram $bot, int $actor, int $id, int $page, int $operationId): void
    {
        $preview = $this->coordination->previewRecovery($actor, $id, $operationId);
        $rows = self::row('IP قبلی', $preview['oldIp'])
            .self::row('IP جدید', $preview['newIp'])
            .self::row('نود', $preview['node'])
            .self::row('آدرس فعلی نود', $preview['address'])
            .self::row('دامنه‌ها', implode('، ', $preview['dns']));
        $notice = 'فقط IP نود و رکوردهای مشخص‌شده هماهنگ می‌شوند؛ تعویض IP آریاسرویس تکرار نمی‌شود و هزینه جدیدی ندارد.'.NetworkIpWarning::suffix($preview['newIp']);
        $plain = '<b>تکمیل هماهنگی IP</b>'
            ."\nIP قبلی: ".TelegramUi::escape($preview['oldIp'])
            ."\nIP جدید: ".TelegramUi::escape($preview['newIp'])
            ."\nنود: ".TelegramUi::escape($preview['node'])
            ."\nآدرس فعلی نود: ".TelegramUi::escape($preview['address'])
            ."\nدامنه‌ها: ".TelegramUi::escape(implode('، ', $preview['dns']))
            ."\n\n".TelegramUi::escape($notice);
        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ تأیید و تکمیل هماهنگی',
                callback_data: 'ari7:recover-confirm:'.$id.':'.$page.':'.$preview['token'], style: ButtonStyle::SUCCESS))
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: 'ari7:status:'.$id.':'.$page));
        $this->render($bot, $plain, $buttons,
            '<h2>تکمیل هماهنگی IP</h2><table bordered striped compact>'.$rows.'</table>'
            .'<footer>'.TelegramUi::escape($notice).'</footer>');
    }

    public function confirmRecovery(Nutgram $bot, string $rawId, string $rawPage, string $token): void
    {
        $resolved = $this->actorAndIds($bot, $rawId, $rawPage);
        if ($resolved === null) {
            return;
        }
        [$actor, $id, $page] = $resolved;
        try {
            $operationId = $this->coordination->confirmRecovery($actor, $id, $token);
            $this->resumeAutomatic($actor, $id, $operationId);
        } catch (Throwable) {
            $this->render($bot, 'تکمیل هماهنگی تأیید نشد؛ وضعیت را بررسی کنید.',
                InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
                    '📋 مشاهده وضعیت', callback_data: 'ari7:status:'.$id.':'.$page)));

            return;
        }

        $this->show($bot, $rawId, $rawPage);
    }

    private function resumeAutomatic(int $actor, int $serverId, int $operationId): void
    {
        $row = $this->changes->status($actor, $serverId);
        if ($row === null || $row['id'] !== $operationId || ! $row['owner'] || ! $row['automatic']) {
            throw new \RuntimeException('This operation cannot be resumed.');
        }
        if (in_array($row['status'], ['accepted', 'awaiting_coordination'], true)) {
            try {
                ContinueArianetIpv4ChangeJob::dispatch($actor, $serverId, $operationId);
            } catch (Throwable $exception) {
                CriticalOperationLog::failure('ipv4_change', 'queue_dispatch', [
                    'operation_id' => $operationId, 'server_id' => $serverId,
                ], $exception);

                throw $exception;
            }
        }
    }

    /** @return array{0:int,1:int,2:int}|null */
    private function actorAndIds(Nutgram $bot, string $rawId, string $rawPage): ?array
    {
        $telegramId = $this->private->id($bot);
        if ($telegramId === null) {
            return null;
        }
        $actor = $this->actors->handle($telegramId);
        if ($actor?->canManageRoles() !== true) {
            $this->menus->denyAccess($bot);

            return null;
        }

        $id = self::positive($rawId, PHP_INT_MAX);
        $page = self::positive($rawPage, 100);
        if ($id === null || $page === null) {
            $this->render($bot, 'شناسه سرور معتبر نیست.',
                InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
                    '◀️ سرورهای ابری', callback_data: 'ari2:list:1')));

            return null;
        }

        return [$actor->userId, $id, $page];
    }

    private static function positive(string $raw, int $max): ?int
    {
        if (preg_match('/\A[1-9][0-9]*\z/D', $raw) !== 1 || strlen($raw) > strlen((string) $max)) {
            return null;
        }
        $value = filter_var($raw, FILTER_VALIDATE_INT);

        return is_int($value) && $value <= $max ? $value : null;
    }

    private static function back(int $id, int $page): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            '◀️ بررسی اتصال‌ها', callback_data: 'ari6:impact:'.$id.':'.$page));
    }

    private static function row(string $label, string $value): string
    {
        return '<tr><td>'.TelegramUi::escape($label).'</td><td><b>'
            .TelegramUi::escape($value).'</b></td></tr>';
    }

    private function render(Nutgram $bot, string $fallback, InlineKeyboardMarkup $buttons, ?string $rich = null): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
        }
        if ($rich !== null) {
            try {
                TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $buttons);

                return;
            } catch (TelegramException) {
                // Preserve the authorized HTML fallback and the same controls.
            }
        }
        if ($bot->isCallbackQuery()) {
            TelegramUi::editText($bot, $fallback, $buttons, 'HTML');

            return;
        }
        $bot->sendMessage(text: $fallback, reply_markup: $buttons, parse_mode: 'HTML');
    }
}
