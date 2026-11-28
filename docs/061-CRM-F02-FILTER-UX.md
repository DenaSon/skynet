# CRM-F02 — رابط فیلترها با Mary UI (2026-11-29)

مالک بازطراحی رابط فیلترها را پس از F01B تأیید کرد. فقط لایه نمایش و وضعیت باز/بسته بودن پنل‌ها؛ همان معیارها، اعتبارسنجی، Actionها، ترتیب، pagination، export و قرارداد preset. بدون Provider call جدید، Migration، تغییر احراز هویت، بات، Mini App یا داده مالی.

- DatePicker رسمی Mary 2.9.11 با Flatpickr 4.6.13 نسخه ثابت، تنها وابستگی لازم و مورد توافق؛ import محلی Vite در crm.js، نه CDN. تاریخ انتخابی Gregorian با فرمت Y-m-d، برچسب فارسی و نمایش شمسی با PersianCalendar موجود؛ تقویم بومی جلالی نیست. بازه با دو انتخابگر مستقل برای حفظ مدل و قرارداد قبلی. DatePicker شرط آخرین تعامل داخل Drawer از static استفاده می‌کند.
- Group برای بازه گزارش و AND/OR؛ اسکرول افقی در موبایل؛ ChoicesOffline برای جست‌وجوی لیست ثابت معیارها بدون endpoint جدید؛ Drawer برای فیلترهای پیشرفته (اعمال زنده، نه draft)، Badge تعداد و نام معیارهای انتخاب‌شده و ترکیب و مشاهده Provider، Modal مدیریت preset، Dropdown عملیات ثانویه با همان تأییدهای قبلی، Stat تعداد نتایج حساب‌ها. انتخاب preset هنوز اعمال خودکار نمی‌کند.
- فقط Shell و منابع CRM؛ فرم فیلتر پرونده مستقل در همین PR تغییر نمی‌کند. دو state نمایشی نباید pagination را reset کنند. CSS/JS مشترک و mary:install ممنوع. عدم ایجاد npm lockfile مطابق سیاست فعلی.
- پذیرش: تست مسیرهای CRM و Livewire، حفظ تمام معیارها و تنظیمات، تاریخ میلادی معتبر و نمایش شمسی، باز/بسته بودن پنل بدون تغییر فیلتر و page، preset/exports و F01B regression، Vite build، PHPStan/Pint/MySQL CI. تست مرورگر واقعی (RTL، iOS، Drawer focus، DatePicker انتخاب/پاک کردن/بازنشانی و بازگشت preset، منو و جست‌وجو) مستقل و لازم است.
