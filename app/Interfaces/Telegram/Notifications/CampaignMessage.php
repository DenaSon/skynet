<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Notifications;

final class CampaignMessage
{
    public const BUTTONS = [
        'buy_service' => ['خرید سرویس', 'sales:buy', 'success'],
        'trial' => ['دریافت تست رایگان', 'sales:trial', 'success'],
        'services' => ['سرویس‌های من', 'sales:subs:list:0', 'primary'],
        'credit' => ['افزایش اعتبار', 'sales:wallet:topup', 'success'],
        'panel' => ['درخواست نمایندگی', 'sales:panel:hub', 'primary'],
        'support' => ['پشتیبانی', 'sales:support', 'primary'],
        'guide' => ['آموزش اتصال', 'sales:help:apps', 'primary'],
    ];

    public const COLORS = ['auto' => 'خودکار', 'success' => 'سبز', 'primary' => 'آبی', 'danger' => 'قرمز'];

    public const TEMPLATES = [
        'welcome' => ['خوش‌آمدگویی', 'trial', "به دناگیت خوش اومدی 💚\n\nبرای آشنایی با سرویس، اول اتصال رو روی دستگاه خودت امتحان کن. از دکمه زیر می‌تونی شرایط تست رایگان رو ببینی."],
        'first' => ['اولین خرید', 'buy_service', "تست دناگیت چطور بود؟\n\nاگر از اتصال راضی بودی، از بین پلن‌ها حجم و مدت مناسب خودت رو انتخاب کن."],
        'renew' => ['یادآوری تمدید', 'services', "برای اینکه وسط کار اتصالت قطع نشه، حجم باقی‌مونده و تاریخ پایان سرویس رو بررسی کن.\n\nجزئیات هر اشتراک در «سرویس‌های من» در دسترسه."],
        'return' => ['بازگشت مشتری', 'buy_service', "خوشحال می‌شیم دوباره همراه دناگیت باشی 💚\n\nاگر دوباره به سرویس نیاز داری، از دکمه زیر پلن‌ها و قیمت‌های فعلی رو ببین."],
        'offer' => ['پیشنهاد ویژه', 'buy_service', "پیشنهاد امروز دناگیت برای شما\n\nاگه پلن‌های آماده با مصرفت جور نیست، موقع خرید حجم و مدت سرویس رو خودت انتخاب کن."],
        'agency' => ['دعوت به نمایندگی', 'panel', "دوست داری فروش سرویس رو شروع کنی؟\n\nبا پنل نمایندگی دناگیت می‌تونی سرویس‌های مشتری‌هات رو مدیریت کنی. برای دیدن شرایط همکاری از دکمه زیر وارد شو."],
        'notice' => ['اطلاعیه عمومی', 'none', "📢 اطلاعیه دناگیت\n\nاگر در اتصال مشکلی داری، از بخش پشتیبانی بات، نام برنامه و نوع دستگاهت رو برای ما بفرست. لطفاً لینک خصوصی اشتراکت رو ارسال نکن."],
    ];

    /** @return array{text:string,callback_data:string,style:string}|null */
    public static function button(string $action, string $color): ?array
    {
        if (! isset(self::COLORS[$color]) || ($action !== 'none' && ! isset(self::BUTTONS[$action]))) {
            throw new NotificationUnavailable('invalid_preview');
        }
        if ($action === 'none') {
            return null;
        }
        [$label, $callback, $default] = self::BUTTONS[$action];

        return ['text' => $label, 'callback_data' => $callback, 'style' => $color === 'auto' ? $default : $color];
    }
}
