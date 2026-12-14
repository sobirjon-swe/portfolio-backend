# Forma va Telegram xabarlari

- V9 forma bir murojaat uchun JSON’dagi ixtiyoriy UUID v4 formatidagi `idempotency_key` qiymatini qayta ishlatadi. Bir xil kalit va saqlanadigan ma’lumotlar `201` qaytaradi. Saqlanadigan ma’lumotlar o‘zgarsa, o‘sha kalit `409 idempotency_conflict` qaytaradi. Eski klientlar kalitsiz ham yubora oladi. Takroriy so‘rovlar ham amaldagi rate limit hisobiga kiradi.
- Murojaat to‘liq saqlangach, Telegram’ga murojaat raqami va xabarning qisqa ko‘rinishi yuboriladi. Masalan, Telegram’dagi `#24` V9 inbox javobidagi `laravel-24` yozuviga mos.
- Autentifikatsiyalangan inbox javobidagi `telegramDelivery` qiymati `sent`, `failed`, `pending` yoki `not_configured` bo‘ladi. Eski yozuvlarda qiymat `null`. `failed` va qolib ketgan `pending` holatlarida portfolio egasi inbox’dagi murojaatni ochib, ko‘rsatilgan kanal orqali javob beradi. Uzilgan Telegram so‘rovida yuborish natijasi noma’lum bo‘lishi mumkin, shuning uchun forma takrori Telegram’ga qayta xabar yubormaydi.

## Lokal tekshiruv

```sh
php artisan test
node tests/Integration/portfolio-submit.mjs
```

HTTP testi vaqtinchalik SQLite bazasi va ikkita lokal PHP serveridan foydalanadi. Telegram so‘rovlari test ichida almashtiriladi.

## Reliz tartibi

1. Yangi PHP kodini yoqishdan oldin `2026_12_14_000000_add_delivery_tracking_to_messages_table.php` migratsiyasini alohida ko‘rib chiqilgan sxema relizi orqali qo‘llang. Yangi ustunlar nullable, shuning uchun eski kod shu sxema bilan ishlaydi.
2. Backend faollashtiruvchisi joriy va nomzod relizlarning migratsiya fayllari ro‘yxati hamda xeshlarini solishtiradi. Sxema bazaga qo‘llangan bo‘lsa ham, ro‘yxatlar farq qilganda standart faollashtirish to‘xtaydi. Sxema relizi jarayonida manifestlar mosligini ta’minlagach PHP kodini faollashtiring.
3. Backend faollashgach, bir xil kalitni ishlatadigan V9 forma kodini chiqaring.
