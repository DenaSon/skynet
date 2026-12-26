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
        'invite' => ['🎁 دریافت لینک دعوت', 'sales:invite', 'success'],
        'panel' => ['درخواست نمایندگی', 'sales:panel:hub', 'primary'],
        'reseller_settings' => ['تنظیمات نمایندگی', 'sales:wl:show', 'primary'],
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
        'yalda_members' => ['یلدا · هدیه کاربران', 'invite', "🍉 یلدا با دناگیت؛ ۱۰۰ هزار تومان هدیه!\n\nفقط ۵ نفر از دوستانت رو دعوت کن تا با لینک تو در دناگیت ثبت‌نام کنن و ۱۰۰ هزار تومان اعتبار هدیه بگیر؛ بدون اینکه دوستانت نیازی به خرید اشتراک داشته باشن!\n\nاعتبار هدیه قابل استفاده برای خرید و تمدید اشتراک است.\n\n⏳ جشنواره ۴۸ ساعته؛ تا ۲ دی، ساعت ۱۵:۳۹ به وقت ایران\n\nیلداتون مبارک ❤️"],
        'yalda_resellers' => ['یلدا · جشنواره نمایندگان', 'credit', "🍉 دو هدیه یلدایی برای نمایندگان دناگیت\n\n🎁 ۱۰٪ اعتبار اضافه\nبرای هر شارژ بیش از یک میلیون تومان، کل مبلغ شارژ به‌علاوه ۱۰٪ اعتبار هدیه به کیف پول شما اضافه می‌شود.\n\n🔥 تخفیف ویژه ۵۰٪\nتخفیف نمایندگان از ۳۵٪ به ۵۰٪ افزایش یافت؛ شامل تمامی پلن‌های آماده و سفارشی.\n\n⏳ اعتبار هر دو پیشنهاد: فقط ۴۸ ساعت\n\nیلداتون مبارک و کسب‌وکارتون پررونق ❤️"],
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
