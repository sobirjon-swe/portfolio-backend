# sobirjonswe.com reliz yo‘riqnomasi

Production’da backend Laravel va PHP 8.4-FPM orqali ishlaydi. Frontend V9 statik artefaktidan foydalanadi. CMS nashr holatiga bog‘liq sahifalarni PHP bridge so‘rov vaqtida chiqaradi.

| Qism | Amaldagi joy |
| --- | --- |
| Public saytlar | `sobirjonswe.com`, `client.sobirjonswe.com`, `recruiter.sobirjonswe.com` |
| Laravel va V9 bridge | `/var/www/sobirjon-portfolio/api`, HTTPS ostida `/api/v1/portfolio/` |
| Faol frontend va seed | Vhostdagi `com-web-…` document root va `/var/www/sobirjon-portfolio/portfolio-frontend/v9/seed` |
| Vhost egasi | VPS operatori. Faollashtiruvchi `/etc/nginx/sites-enabled/sobirjonswe-com` dan frontend root’ni oladi. Uch domen uchun faol server bloklarini operator tekshiradi. |
| Reliz jurnali | `/var/www/sobirjon-portfolio/.ci-releases/{backend,frontend}-active.json` va GitHub Actions’dagi checksum bilan aktivatsiya tasdig‘i |

Production relizlari har bir repodagi `main` workflow orqali yuklanadi va GitHub OIDC bilan faollashadi. `portfolio-ci` SSH hisobiga stage va aktivatsiya topshiriqlari delegatsiya qilingan. Baza migratsiyasi, vhost va aktivatorni VPS operatori boshqaradi. Yangilangan TLS sertifikatlari ham uch domenni qamrashi kerak.

## Relizdan oldin

1. Ikkala reliz SHA va arxiv checksum’larini qayd eting. Nginx konfiguratsiyasi, joriy frontend va backend SHA, root va seed yo‘llari, SQLite zaxirasining joyi qayd etilsin. Asl konfiguratsiya nusxasini VPS’da operatorga cheklangan holda saqlang. `nginx -T` orqali uch domen bo‘yicha faol root, server bloklari, location ustuvorligi va FPM socketni tekshiring.
2. Izolyatsiyalangan muhitda Laravel suite va `node tests/Integration/portfolio-submit.mjs` ni bajaring. Frontend root’da `npm ci`, `npm run build` va `node scripts/check-v9.mjs --dist dist` ni bajaring. Backend root’da sibling frontend checkoutning dist va seed’i bilan `node tests/Integration/publication.mjs ../portfolio-frontend/dist ../portfolio-frontend/v9/seed` ni ishlating. VPS operatori sahnalashtirilgan ikkita arxivni `sudo python3 deploy/staging-smoke.py FRONTEND_SHA256 BACKEND_SHA256` buyrug‘i bilan ham tekshirishi mumkin. Argumentlar arxiv SHA-256 qiymatlari.
3. Quyidagi sxema bosqichini bajaring. Backend aktivatori joriy va nomzoddagi barcha migratsiya fayllarining nom va SHA-256 xeshlarini solishtiradi.
4. VPS’da faol `portfolio-activate` versiyasini operator tasdiqlasin. Ko‘rib chiqilgan yangilanishni o‘rnatishda `deploy/` ichidan `sudo bash install-production-receiver.sh` ishlatiladi. Yangilangan aktivator faollashtirishdan oldingi pointerlarni tekshiruv xatosidan keyin o‘zi tiklaydi. Oldingi aktivator ishlatilsa, yangi backend SHA va frontend marshrut tekshiruvini CI aktivatsiya tasdig‘idan so‘ng bajaradi. Bunday CI xatosida operator rollback qiladi.

### SQLite sxemasini alohida chiqarish

Bu ish VPS operatori bilan alohida ko‘rib chiqiladi. Admin va aloqa trafigi bilan muvofiqlashtirilgan oynada bajaring. `/var/www/sobirjon-portfolio/data/portfolio.sqlite` amaldagi staging kodida ko‘rsatilgan. Faol Laravel konfiguratsiyasi aynan shu SQLite fayliga qarashini operator tasdiqlaydi. Boshqa yo‘l yoki DB drayveri chiqsa, uning tasdiqlangan backup va migratsiya amallaridan foydalaning.

1. SQLite backup API ishlatilgan zaxira oling. `db` ni tasdiqlangan faol faylga, `backup` ni faqat operator o‘qiydigan katalogdagi yangi faylga o‘rnating. `sqlite3 "$db" ".backup '$backup'"` ortidan `sqlite3 "$backup" 'PRAGMA quick_check;'` natijasi `ok` bo‘lishini tekshiring. Bu usul SQLite WAL yozuvlarini ham backupga oladi.
2. Ko‘rib chiqilgan backend artefaktidan migratsiyaning aynan o‘sha faylini oling. U `2026_12_14_000000_add_delivery_tracking_to_messages_table.php` nomi bilan operator boshqaradigan, `www-data` o‘qiy oladigan katalogda bo‘lsin. `schema_file` shu faylning mutlaq manzili. SHA-256 nomzoddagi fayl bilan tengligini tekshiring. Faol Laravel yo‘li orqali faqat shu migratsiyani qo‘llang.

   ```sh
   live=/var/www/sobirjon-portfolio/api
   sudo -u www-data /usr/bin/php8.4 "$live/artisan" migrate --path="$schema_file" --realpath --force
   sqlite3 "$db" "SELECT migration FROM migrations WHERE migration = '2026_12_14_000000_add_delivery_tracking_to_messages_table';"
   sqlite3 "$db" "PRAGMA table_info('messages'); PRAGMA index_list('messages'); PRAGMA index_info('messages_idempotency_key_unique');"
   ```

3. Ikkita nullable ustun va `idempotency_key` ustunidagi unikal indeksni tasdiqlang. Qo‘llangan faylni bir xil xesh bilan faol Laravel katalogining `database/migrations/` ichiga operator huquqi bilan joylang. Nomzod va faol manifestlarning to‘liq mosligini faollashtirishdan avval tekshiring. Joriy va nomzodda bundan boshqa farq chiqsa, uni alohida ko‘rib chiqing.

## Faollashtirish

1. Backendni uning `main` workflow’i orqali faollashtiring. `activated backend` yozuvida SHA va arxiv checksum’i kutilgan qiymatlar bo‘lsin. Backend smoke yangi SHA’ni `GET /api/v1/portfolio/release` orqali tasdiqlaydi. CMS uch tilda, CV uch tilda va autentifikatsiyasiz admin session ishlashi ham tekshiriladi.
2. Eski Laravel’da nashr qilingan blog va yangiliklarni V9 CMS’ga o‘tkazing. Faol backend katalogida `sudo -u www-data /usr/bin/php8.4 portfolio/import-editorial.php` dry run natijasidagi URL va sonlarni tekshiring. Natija mos kelsa, xuddi shu buyruqni `--apply` bilan ishga tushiring. Import mavjud CMS faylini zaxiralaydi. Ikkinchi dry run `0 available to import` qaytarishi kerak. Importdan keyingi editorial yozuvlar V9 CMS orqali nashr qilinadi.
3. Operator [public routing yo‘riqnomasi](portfolio-public-routing.md) bo‘yicha uchta HTTPS vhostga mos Nginx qoidalarini kiritsin. `sudo nginx -t && sudo systemctl reload nginx` orqali tasdiqlang. Shu vaqtda eski frontend bilan asosiy sahifalar, mavjud loyiha, API, CV va adminni tekshiring. Yangi frontendning dinamik loyiha andozalariga o‘tishi shu routingga bog‘liq.
4. Frontendni o‘zining `main` workflow’i orqali faollashtiring. Build nomzod `dist`ni arxivlanishidan oldin tekshiradi. Faollashtirishdan so‘ng CI marker SHA, uch til, CMS’da nashr qilingan sahifalar, admin, sitemap va haqiqiy 404’larni HTTPS’dan tekshiradi. Apex’dan tashqari mijoz va rekruter domenlari ham tekshiriladi.
5. Har ikkala CI natijasini, tekshirilgan SHA’larni va vhost nusxasi joyini reliz yozuviga kiriting. Production’ga test murojaati yuborilmaydi. Aloqa yozuvi, retry va Telegram kontrakti izolyatsiyalangan testda tekshiriladi.

Smoke’larni qayta ishlatish uchun tegishli checkoutda:

```sh
python3 deploy/portfolio-activate --verify-live "$backend_sha"
node scripts/check-v9.mjs --published --commit "$frontend_sha"
```

## Rollback

- Aktivator tekshiruvi xato qilsa, frontend root va seed yoki backend pointeri avtomatik almashtirib qaytariladi. Backend uchun `php8.4-fpm` qayta yuklanadi. GitHub’dagi keyingi public smoke xato qilsa, operator faol SHA, xizmat holati va konfiguratsiyani tekshiradi.
- Xuddi shu sxemaga mos avvalgi xatti-harakatni yangi Git relizi orqali qaytaring. Aloqa migratsiyasi fayli va maxfiy storage saqlansin. Dinamik routing va frontend artefakti o‘zaro mos bo‘lishi kerak. Eski frontend artefaktini qaytarish zarur bo‘lsa, avval uni backendning moslik qatlami bilan tekshiring. Eski backendga qaytishdan oldin PHP bridge routingga bog‘liq frontend va Nginx qoidalarini birga qaytaring.
- Shoshilinch VPS rollbackni operator relizlar lock’i ostida tayyorlangan va staging’da sinovdan o‘tgan oldingi pointerlar bilan bajaradi. Frontend root va seed juftligini tiklang. Backend path o‘zgarganda `sudo systemctl reload php8.4-fpm` ishlating. Nginx nusxasi tiklansa, `sudo nginx -t && sudo systemctl reload nginx` ni bajaring. Faol SHA va HTTP holatlarini qayta tekshiring. Reliz jurnalida oldingi aktivatsiya yozuvi saqlanadi. VPS’dagi qo‘lda rollover va uning natijasi reliz yozuvida qayd etiladi.

Qo‘shimcha PHP xavfsizlik sarlavhalarini sinash uchun uch domen va adminni staging’da tekshiring. Sayt bo‘yicha CSP o‘zgarishi Report-Only rejimida boshlanganidan keyin brauzer konsoli va report yig‘uvchisini tekshiring. HSTS qarorini uch domenning HTTPS va redirect xatti-harakatiga bog‘lang.
