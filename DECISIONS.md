# Kararlar

Verilmiş kararlar. `T-xx` kimlikleri [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md) §10'daki dizine karşılık gelir.
Henüz verilmemiş kararlar burada değil, REQUIREMENTS §11'de (`Ö-xx`) durur. Aşamasında konuşulup karara bağlanınca
buraya taşınır.

Her karar aynı biçimde yazılır:

- **Karar:** Ne kararlaştırıldığı ve kimin karar verdiği (kullanıcı ya da kurulum sırasında Claude).
- **Gerekçe:** Yalnızca kullanıcının söylediği sebepler ya da şartnamenin ilgili maddesi. Sebep konuşulmadıysa
  "Konuşulmadı" yazılır.
- **Claude'un notu:** Claude'un teknik çıkarımı ya da önerisi. Ortak bir gerekçe değildir.
- **Durum:** Ya "Uygulandı, doğrulandı" (kanıtıyla) ya da "Seçildi, doğrulanacak" (aşamasıyla).

Tüm kararlar 2026-12-01 tarihlidir.

## 1. Uygulama mimarisi (T-01, T-02, T-14)

- **Karar (kullanıcı):**
  - Tek bir Laravel 13 / PHP 8.4 uygulaması.
  - Vue 3 + TypeScript SPA ile JSON API aynı repoda ve aynı origin'den sunulur.
  - Web (`app`) ve queue worker (`queue`) aynı kodu kullanan ayrı süreçlerdir.
  - Mock provider uygulamanın dışında, ayrı bir HTTP servisidir.
  - Sorumluluklar ayrılır, controller'lar ince tutulur ve gereksiz katman eklenmez.
- **Gerekçe:** Aynı origin için: "ayrı frontend deployment gerekmiyor". Vue şartnamenin frontend şartıdır (R-24).
  Diğer maddeler konuşulmadı.
- **Ek karar (Claude, kurulum sırasında):** CORS kapalı (`config/cors.php` → `paths: []`).
- **Claude'un notu:** Aynı origin'den sunulan bir SPA'nın CORS'a ihtiyacı yoktur. CORS açık bırakılırsa başka
  siteler, kullanıcının tarayıcısı üzerinden state değiştiren endpoint'leri çağırabilir.
- **Durum:**
  - Uygulama, SPA kabuğu ve CORS ayarı: uygulandı, doğrulandı (AL-1 – AL-3, AL-6).
  - Web ve worker konteynerleri ayağa kalkıyor. Worker'ın gerçekten iş işlemesi Aşama 2'de görülecek.
  - Mock provider: seçildi, doğrulanacak (Aşama 8).

## 2. Veritabanı: PostgreSQL (T-03)

- **Karar:** PostgreSQL (kullanıcı). Sürüm 18 olarak seçildi ve kuyruk, cache ile session da Laravel'in database
  sürücüleriyle aynı veritabanında tutulur (Claude, kurulum sırasında).
- **Gerekçe:** Konuşulmadı.
- **Durum:** Uygulandı, doğrulandı (AL-5).

## 3. Kuyruk: database queue, işler tekrar çalışabilir (T-04, T-15)

- **Karar (kullanıcı):**
  - Laravel database queue kullanılır.
  - Bir kuyruk işi birden fazla kez çalışabilir. Engellenecek olan, aynı mesajın provider'a ikinci kez
    gönderilmesidir.
  - Atomiklik deneyinde kayıt ve iş, aynı açık PostgreSQL bağlantısı üzerinden aynı transaction'da yazılır.
- **Gerekçe:** Database queue seçiminin gerekçesi konuşulmadı. Engellenecek olan şey şartnamenin "aynı kişiye
  aynı mesaj iki kez gitmez" maddesidir (R-11).
- **Aşama 2 bulguları** (`tests/Experiments/worker-crash.sh`):
  - SIGKILL ile ölen bir worker'ın işi rezerve durumda kalır ve `retry_after` dolunca başka bir worker'a verilir.
    Deneyde bu 6,1 sn sürdü (`retry_after` = 6 sn).
  - İşin gerçekten yeniden çalışması, izin verilen deneme sayısına bağlıdır. `tries=3` ile iş 2. denemede
    tamamlandı. `tries=1` ile (`queue:work` varsayılanı ve şu anki `queue` servisi) iş çalıştırılmadan
    `MaxAttemptsExceededException` ile `failed_jobs`'a düştü.
- **Claude'un notu:**
  - Atomiklik, kuyruğun uygulamayla aynı bağlantıyı kullanmasına (`DB_QUEUE_CONNECTION` boş) ve job'un commit'e
    ertelenmemesine (`after_commit: false`) dayanır; bunlardan biri değişirse `QueueAtomicityTest` başarısız olur.
  - Çökmeden sonra da tamamlanması gereken işler için deneme sayısı açıkça ayarlanmalı. `retry_after` işin en uzun
    süresinden büyük olmalı; değilse hâlâ çalışan bir iş ikinci bir worker'a verilebilir. Bunlar Ö-10 ve Ö-12'de
    konuşulacak.
  - Tekrar gönderimi önleme yöntemi açık (Ö-11).
- **Durum:**
  - Atomiklik: uygulandı, doğrulandı (Aşama 2, `QueueAtomicityTest`; negatif kontrolle).
  - Çöken worker'ın işinin başka bir worker'a geçmesi: doğrulandı (Aşama 2 deneyi).
  - Tekrar gönderim koruması: seçildi, doğrulanacak (Aşama 8 ve 10).

## 4. Frontend ve bağımlılıklar (T-08, T-09)

- **Karar (kullanıcı):**
  - Vue Router, ekranlara adres gerektiğinde eklenir.
  - Pinia ve API sürümleme gibi ekler somut ihtiyaçla seçilir.
  - Başlangıçta component state ve composable'larla ilerlenir.
  - Kurulumda yalnızca gerekli paketler kurulur.
- **Gerekçe:** "Somut ihtiyaçla seçelim", "sade ilerleyelim", "sadece gerekli kurulumları yap".
- **Ek kararlar (Claude, kurulum sırasında, bu talimata göre):**
  - HTTP için axios yerine native `fetch` kullanılır.
  - Skeleton'daki kullanılmayan `concurrently` ve `@laravel/multiplex` kaldırıldı.
  - PHP testleri için skeleton'ın PHPUnit'i tutuldu, Pest eklenmedi.
- **Claude'un notu:** `fetch`, stream okumak için gereken `ReadableStream`'i doğrudan sunar.
- **Durum:** Geçerli. `fetch` ile stream okuma: seçildi, doğrulanacak (Aşama 3).

## 5. Stream ve canlı takip (T-06, T-07)

- **Karar (kullanıcı):** AI içeriği gerçekten stream edilir. Gönderim dashboard'u 1–2 sn aralıkla polling yapar ve
  gönderim terminal duruma gelince durur.
- **Gerekçe:** Stream için şartnamenin "ekrana stream edilerek akar" maddesi (R-05). Polling için: "başlangıçta
  yeterli".
- **Durum:** Seçildi, doğrulanacak. HTTP hattı Aşama 3'te, gerçek Claude stream'i Aşama 9'da, polling Aşama 8'de.
  Stream protokolü açık (Ö-03).

## 6. Geliştirme ortamı: Docker Compose (T-11)

- **Karar (Claude, kurulum sırasında):**
  - Her şey Docker'da çalışır. Kaynak kod bind-mount edilir ve konteynerler host kullanıcısının UID/GID'iyle
    çalışır.
  - Entrypoint bağımlılıkları, `.env` dosyasını, `APP_KEY`'i ve migration'ları hazırlar.
  - Asset'ler tek seferlik build ile üretilir; HMR için `make vite` kullanılır.
  - Web sunucusu `php artisan serve`, 4 worker ile (`--no-reload`).
- **Gerekçe:** Şartname `docker compose up` ile tek komutla kurulum ister (R-26). Makinede PHP kurulu değildi.
  Diğer ayrıntılar konuşulmadı.
- **Claude'un notu:** 4 worker, uzun süren bir stream'in diğer istekleri bloklamaması için seçildi. `artisan serve`
  bir geliştirme sunucusudur; stream'i taşıyamazsa Ö-19 konuşulur.
- **Durum:** Kurulum uygulandı, doğrulandı (AL-6, temiz klonda `-d --wait` ile). Stream altında `artisan serve`:
  seçildi, doğrulanacak (Aşama 3).

## 7. Testler (T-12, T-16)

- **Karar:**
  - PHPUnit testleri ayrı bir PostgreSQL test veritabanında (`campaign_composer_test`) çalışır ve `phpunit.xml`
    boş bir `ANTHROPIC_API_KEY` değerini zorlar (Claude, kurulum sırasında).
  - Uçtan uca bir Playwright akışı yazılır (kullanıcı).
- **Gerekçe:** Testlerin gerçek key olmadan çalışması şartnamenin maddesidir (R-20). Playwright'ın amacı, düzenlenen
  mesajın provider'a ulaştığını kanıtlamaktır. Testlerin PostgreSQL'e karşı çalışması konuşulmadı.
- **Ek karar (Claude, Aşama 2):** Testler geliştirme veritabanına üç katmanla kapatıldı:
  - Yalnızca test veritabanına bağlanabilen bir test rolü (`docker/postgres/initdb`).
  - `phpunit.xml`'de zorlanan test veritabanı ve rolü.
  - `_test` ile bitmeyen bir veritabanında testi başlatmayan `TestCase` kontrolü.
  Gerçek transaction'ları commit eden testler `DatabaseTruncation` kullanır ve arkalarında satır bırakmaz.
  PHPUnit dışında çalışan deney script'leri (`tests/Experiments/`) aynı korumayı kendileri uygular. Veritabanı
  ayarları açıkça verilir ve cache'lenmiş config yok sayılır. Laravel ile `psql`'in gerçekte bağlandığı veritabanı ve
  rol kontrol edilir. Bunlardan biri test veritabanı ya da superuser olmayan bir rol değilse script hiçbir şey
  yazmadan durur.
- **Gerekçe (ek karar):** Kullanıcının "testlerin geliştirme veritabanına dokunamayacağını güvenceye al" isteği ve
  deney script'inin de bu korumadan geçmesi isteği.
- **Claude'un notu:** PostgreSQL, testlerin üretimdeki veritabanıyla aynı SQL davranışını görmesi için seçildi.
- **Durum:** Test veritabanı, test rolü, key zorlaması ve deney script'inin koruması uygulandı, doğrulandı (AL-5,
  `TestDatabaseTest`, PLAN Aşama 2 kanıtı). Playwright: seçildi, Aşama 8'de eklenecek. Mock LLM'in bağlanacağı
  katman açık (Ö-24).

## 8. Claude entegrasyonu (T-05)

- **Karar:** Resmî Anthropic PHP SDK (kullanıcı). Key ve model `config/services.php` üzerinden okunur; varsayılan
  model `claude-opus-5-5` (Claude, kurulum sırasında).
- **Gerekçe:** Key'in `.env` içindeki `ANTHROPIC_API_KEY` değişkeninden okunması şartnamenin maddesidir (R-21). SDK
  ve model seçimi konuşulmadı.
- **Claude'un notu:** `claude-opus-5-5` kurulum sırasındaki güncel Opus modeliydi. Model ayarları Ö-21'de
  konuşulacak.
- **Durum:** Kuruldu; henüz çağrı yapan kod yok. Seçildi, doğrulanacak (Aşama 9).

## 9. Kod kalitesi araçları (T-13)

- **Karar (Claude, kurulum sırasında):** Pint (Laravel preset), Larastan level 8, `vue-tsc`, ESLint ve Prettier.
  Hepsi `make check` ile çalışır.
- **Gerekçe:** Kullanıcının "best practice'lere uygun tanımla" isteği. Araçlar ve seviyeleri ayrıca konuşulmadı.
- **Durum:** Uygulandı, çalıştırıldı (Aşama 0).

## 10. API biçimi (T-10)

- **Karar (kullanıcı):** Kampanya oluşturma, düzenleme, onaylama ve raporlama için açık JSON endpoint'leri
  kullanılır. Doğrulama Laravel'in standart araçlarıyla yapılır.
- **Gerekçe:** Konuşulmadı.
- **Durum:** Seçildi; Aşama 5'ten itibaren uygulanacak. Endpoint listesi henüz yok (U-01).

## 11. Geliştirme sırası ve çalışma yöntemi

- **Karar (kullanıcı):**
  - Sıra: iki küçük deney (atomik kuyruk, streaming), mock LLM ile uçtan uca kampanya, gerçek Claude ve
    sağlamlaştırma, arayüz, teslim provası.
  - Yetişme sorunu olmazsa dört bonus da yapılır.
  - Yapılmamış bir iş ya da çalıştırılmamış bir test yapılmış gibi gösterilmez.
  - Teknik ayrıntılar ilgili aşamada çözülür.
- **Gerekçe:** Sıranın gerekçesi konuşulmadı. Bonuslar için: "yetişmeme durumu olmazsa".
- **Claude'un notu:** Bonusları teslim provasından önceye koymak Claude'un düzenlemesidir; prova her durumda en sona
  kalır.
- **Durum:** Geçerli. Ayrıntılar [docs/PLAN.md](docs/PLAN.md) dosyasında.

## Gerekçesi netleştirilecekler

Aşağıdaki kararların gerekçesi konuşulmadı. Kullanıcıyla birlikte netleştirilecek:

- §1: PHP / Laravel ve TypeScript seçimi, web ile worker'ın ayrı süreçler olması, mock provider'ın ayrı HTTP servisi
  olması
- §2: PostgreSQL
- §3: Database queue
- §8: Resmî SDK
- §10: Açık JSON endpoint'leri
- §11: Deneylerin ve mock LLM'in öne alınması

Claude'un kurulum sırasında verdiği kararlar (§1 CORS, §4 ek kararlar, §6, §7 test veritabanı, §9) kullanıcıyla
ayrıca konuşulmadı. Kullanıcı itiraz ederse değiştirilir.
