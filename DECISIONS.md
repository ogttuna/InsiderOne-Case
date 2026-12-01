# Kararlar

Önemli teknik kararlar, gerekçeleri ve bilinen bedelleri. Yeni kararlar ilgili değişiklikle birlikte buraya eklenir.

## 1. Laravel 13 + PHP 8.4 monoliti, SPA aynı origin'den sunulur

Vue SPA ve JSON API aynı repoda ve aynı Laravel uygulamasında. Laravel, `routes/web.php` içindeki catch-all rota
ile SPA kabuğunu (`app.blade.php`) sunar. `/api/*` ve `/up` bu rotanın dışında tutulur. API `routes/api.php`
altındadır.

- **Neden:** Ayrı frontend deployment'ına, CORS ayarına ya da token taşımaya gerek kalmaz. Tek imaj ve tek port
  yeterli olur.
- **Sonuç:** CORS bilinçli olarak kapalı (`config/cors.php` → `paths: []`). Bu, başka sitelerin kullanıcının
  tarayıcısı üzerinden onay ya da gönderim gibi state değiştiren endpoint'leri çağırmasını da engeller.

## 2. Veritabanı: PostgreSQL 18

Uygulama verisi, kuyruk, cache ve session aynı PostgreSQL'de tutulur.

- **Neden:** Tek veri altyapısı yeter. JSONB, kısmi/benzersiz index'ler ve satır kilitleme ileride segment kuralı,
  tekrar gönderim koruması ve kuyruk için işe yarar.

## 3. Kuyruk: Laravel database queue (Redis yok)

- **Neden:** Ek servis gerektirmez. Laravel PostgreSQL'de `FOR UPDATE SKIP LOCKED` ile iş çektiği için birden
  fazla worker güvenle çalışabilir. Job kayıtları uygulama verisiyle aynı veritabanında durduğu için tutarlılık
  takibi kolaylaşır.
- **Bedel:** Çok yüksek throughput'ta Redis daha verimli olur. Kanal başına 100 msg/sn hedefinin bu kurulumla
  karşılandığı gönderim adımında ölçülecek.

## 4. Bağımlılıklar somut ihtiyaç doğunca eklenir

- Pinia ve API sürümleme (`/api/v1`) şimdilik yok. Vue Router, ekranlara adres gerektiğinde eklenecek.
- Frontend durumu component state ve composable'larla yönetiliyor.
- HTTP istemcisi olarak axios yerine native `fetch` kullanılıyor. AI içeriğini stream okumak için
  `ReadableStream` gerekiyor ve `fetch` bunu doğrudan destekliyor.
- Skeleton'daki kullanılmayan `concurrently` ve `@laravel/multiplex` kaldırıldı. Test aracı olarak skeleton'ın
  varsayılanı PHPUnit kullanılıyor, Pest eklenmedi.

## 5. AI içeriği gerçekten stream edilir, gönderim takibi polling ile yapılır

- **Stream:** Claude yanıtı SDK'nın streaming API'siyle alınır ve HTTP üzerinden tarayıcıya parça parça aktarılır.
- **Takip:** Dashboard durumu 1–2 sn arayla sorgular ve gönderim terminal duruma gelince durur. WebSocket
  (Reverb) ek servis ve karmaşıklık getirir; bu ihtiyaç için polling yeterli.

## 6. Docker öncelikli geliştirme ortamı

- `docker compose up` tek komutla her şeyi kurar ve başlatır. Bunu idempotent bir entrypoint yapar: bağımlılıklar,
  `.env`/`APP_KEY` ve migration'lar.
- Kaynak kod bind-mount edilir. Konteynerler host kullanıcısının UID/GID'iyle çalışır, böylece `vendor/` ve
  `node_modules/` host'ta düzenlenebilir kalır.
- Asset'ler varsayılan olarak tek seferlik build ile üretilir. HMR isteyen `make vite` kullanır.
- Web sunucusu `php artisan serve` ve `PHP_CLI_SERVER_WORKERS=4` (`--no-reload` ile). Birden fazla worker olduğu
  için uzun süren bir AI stream'i diğer istekleri bloklamaz.
- **Bedel:** `artisan serve` bir geliştirme sunucusu. Production'da FrankenPHP ya da nginx + php-fpm kullanılmalı.
  Stream'in bu sunucuda sorunsuz çalıştığı streaming adımında doğrulanacak.

## 7. Testler PostgreSQL'e karşı çalışır ve gerçek Claude API'ye çıkmaz

- **Neden:** Testlerin SQL davranışı üretimle aynı olmalı (JSONB, kilitleme, index'ler). SQLite bu farkları
  gizler.
- Testler ayrı `campaign_composer_test` veritabanını kullanır (`docker/postgres/initdb`). `phpunit.xml` hem bu
  veritabanını hem de boş bir `ANTHROPIC_API_KEY` değerini `force` ile zorlar. LLM erişimi bir arayüz arkasında
  olacak ve testlerde fake bir implementasyon bağlanacak.

## 8. Claude entegrasyonu: resmî PHP SDK

- Resmî `anthropic-ai/sdk` paketi kullanılıyor. Key ve model `config/services.php` üzerinden okunur
  (`ANTHROPIC_API_KEY`, `ANTHROPIC_MODEL`). Kod içinde `env()` kullanılmaz.
- Varsayılan model `claude-opus-5-5`. Ortam değişkeniyle değiştirilebilir.

## 9. Kod kalitesi araçları

Pint (Laravel preset), Larastan level 8, `vue-tsc` (strict ve `noUncheckedIndexedAccess`), ESLint (Vue ve
TypeScript önerilen kuralları) ve Prettier. Hepsi `make check` ile birlikte çalışır.

## Açık kararlar (ilgili adımda verilecek)

- Segment kuralı formatı (izin verilen alan ve operatörlerin beyaz listesi)
- Retry ve backoff stratejisi, rate limiting yöntemi
- Tekrar gönderim koruması (idempotency anahtarı ve benzersiz kısıtlar)
- Mock provider'ın tasarımı (ayrı servis mi, uygulama içi endpoint mi)
- Kimlik doğrulama gerekip gerekmediği
