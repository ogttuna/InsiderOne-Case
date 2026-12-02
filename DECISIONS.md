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
- **Durum:** Geçerli. `fetch` ile stream okuma: seçildi, doğrulanacak (Aşama 3). Vue Router Aşama 7'de, kampanya
  sayfasının adresi için eklendi (§16).

## 5. Stream ve canlı takip (T-06, T-07, T-17)

- **Karar (kullanıcı):**
  - AI içeriği gerçekten stream edilir. Gönderim dashboard'u 1–2 sn aralıkla polling yapar ve gönderim terminal
    duruma gelince durur.
  - Stream protokolü NDJSON'dır (Aşama 3, Ö-03).
  - Bağlantı koparsa ekran "tamamlandı" demez, hata gösterir.
  - Deneyler gerçek API'ye para harcamadan yapılır: yerel bir sahte Claude servisi gerçek API gibi yanıt verir ve
    yanıt resmî SDK'dan geçip uygulamaya ve ekrana ulaşır.
- **Gerekçe:** Stream için şartnamenin "ekrana stream edilerek akar" maddesi (R-05). Polling için: "başlangıçta
  yeterli". Sahte servis için: para harcamamak ve SDK yolunu da denemek. NDJSON seçiminin gerekçesi konuşulmadı.
- **Ek kararlar (Claude, Aşama 3):**
  - Her NDJSON satırı bir olaydır: `delta` (metin parçası), `done` (yanıt tamamlandı) ya da `error`. Bir yanıt ancak
    SDK `message_stop` olayını iletmişse `done` ile biter; başka her bitiş `error` olur. İstemci de `done` gelmeden
    biten bir bağlantıyı başarısız sayar.
  - Sahte Claude servisi gerçek API'nin SSE olaylarını üretir. Aşama 6'da mock LLM olarak normal kuruluma alındı
    (§15).
  - Deney endpoint'i yalnızca `local` ve `testing` ortamlarında açıktı ve her zaman sahte servise bağlanıyordu.
    Aşama 6'da gerçek üretim akışı gelince kaldırıldı.
- **Claude'un notu:** `artisan serve` yanıtı `Connection: close` ile ve uzunluk bilgisi olmadan gönderiyor. Bu yüzden
  HTTP düzeyinde normal bitiş ile kopma ayırt edilemiyor; `done` olayı bu yüzden gerekli. Sahte servisle SDK'nın
  HTTP katmanında çalışmak, Ö-24 (mock LLM'in bağlanacağı katman) için bir veri; karar Aşama 6'da verilecek.
- **Durum:**
  - Stream hattı (sahte servis, SDK, NDJSON, tarayıcı): uygulandı, doğrulandı (PLAN Aşama 3 kanıtı).
  - Gerçek Claude stream'i: seçildi, doğrulanacak (Aşama 9).
  - Polling: seçildi, doğrulanacak (Aşama 8).

## 6. Geliştirme ortamı: Docker Compose (T-11)

- **Karar (Claude, kurulum sırasında):**
  - Her şey Docker'da çalışır. Kaynak kod bind-mount edilir ve konteynerler host kullanıcısının UID/GID'iyle
    çalışır.
  - Entrypoint bağımlılıkları, `.env` dosyasını ve `APP_KEY`'i hazırlar. Migration ve seed'i yalnızca `app`
    servisinin başlangıç komutu çalıştırır (§12).
  - Asset'ler tek seferlik build ile üretilir; HMR için `make vite` kullanılır.
  - Web sunucusu `php artisan serve`, 4 worker ile (`--no-reload`).
- **Gerekçe:** Şartname `docker compose up` ile tek komutla kurulum ister (R-26). Makinede PHP kurulu değildi.
  Diğer ayrıntılar konuşulmadı.
- **Karar (kullanıcı, Aşama 3, Ö-19):** Web sunucusu şimdilik değiştirilmez.
- **Gerekçe (Ö-19):** "Sunucuyu şimdilik değiştirmeye gerek yok."
- **Claude'un notu:** 4 worker, uzun süren bir stream'in diğer istekleri bloklamaması için seçildi. Aşama 3'te ana
  süreç de istek karşıladığı için eşzamanlı kapasite 5 istek olarak ölçüldü: 5 stream açıkken 6. istek bir stream
  bitene kadar bekliyor. `artisan serve` bir geliştirme sunucusudur; bu sınır sorun olursa FrankenPHP ya da nginx +
  php-fpm konuşulabilir.
- **Durum:** Kurulum uygulandı, doğrulandı (AL-6, temiz klonda `-d --wait` ile). Stream altında `artisan serve`:
  doğrulandı (PLAN Aşama 3 kanıtı).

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

## 12. Alıcı verisi, seed ve demo referans tarihi (T-18, T-19; Aşama 4, Ö-25)

- **Karar (kullanıcı):**
  - Alıcılar `recipients`, alışveriş geçmişi `recipient_events` tablosunda tutulur. SMS ve e-posta izinleri
    `recipients` üzerinde kolondur.
  - Seed 3.000 sahte alıcı üretir. `recipients.locale` kolonu vardır ve varsayılanı `tr`'dir. Olaylarda tutar
    (`amount`) tutulmaz.
  - Seed yalnızca eksik kayıtları ekler. Var olan bir kişiyi, iznini ya da olayını değiştirmez.
  - İlk kurulumda bir demo referans tarihi belirlenip saklanır. Örnek olaylar ve "son 30 gün" gibi kitle pencereleri
    bu tarihe göre hesaplanır. Kuyruk ve retry gerçek saatle çalışır. Bu davranış README'de anlatılır.
  - Telefonlar `+999` ile başlayan, e-postalar `example.com` alan adlı mock verilerdir.
  - 6 kişilik referans veri seti (ACCEPTANCE) aynen kalır.
- **Gerekçe:**
  - `locale`: "Dil bonusunu da yapacağız."
  - `amount`: "Şimdilik kullanmıyoruz."
  - Seed: Mevcut kişi, izin ve olaylar değişmesin; eksikleri eklemesi yeter.
  - Referans tarihi: Demo için örnek olaylar ve son 30 gün hesabı aynı tarihe göre çalışsın.
  - Telefon ve e-posta: Mock veri olarak düşünülüyor.
  - Tablo yapısı ve 3.000 kişi: Claude'un önerisi onaylandı; ayrıca bir gerekçe konuşulmadı.
- **Ek kararlar (Claude, Aşama 4):**
  - Her alıcının sabit bir anahtarı var (`external_ref`: `seed-00001` … `seed-03000`, `ref-K1` … `ref-K6`). Seed
    eksikleri bu anahtarla bulur.
  - Her alıcı, numarasından türetilen sabit bir rastgelelik tohumuyla üretilir. Silinen bir alıcı yeniden
    eklenirse aynı bilgilerle ve aynı olaylarla gelir.
  - Seed tek bir transaction'da ve bir advisory lock altında çalışır. Yarıda kalırsa hiçbir şey yazılmaz; iki seed
    aynı anda çalışmaz.
  - Demo referans tarihi, ilk kullanıldığı günün başlangıcıdır (UTC) ve `demo_settings` tablosunda tutulur.
    Olaylar bu tarihten önceki 90 güne yayılır.
  - Migration ve seed `app` servisinin başlangıç komutunda çalışır, entrypoint'te değil. Böylece `make test` ve deney
    script'leri gibi tek seferlik komutlar hiçbir zaman migration ya da seed çalıştırmaz. Önceki `RUN_MIGRATIONS`
    bayrağı kaldırıldı.
  - `db` servisine de `restart: unless-stopped` eklendi. Makine yeniden başlayınca `db` kalkmıyor, `app` ve `queue`
    onsuz yeniden başlamaya çalışıyordu.
  - 6 kişilik veri seti ayrı bir seeder'dadır (`ReferenceAudienceSeeder`). `docker compose up` ile yüklenmez;
    testlerde kullanılır.
  - Seed dağılımı:
    - Şehirler ağırlıklı: İstanbul %35, Ankara %15, İzmir %12, Bursa ve Antalya %8, Kocaeli ve Konya %6, Adana ve
      Gaziantep %5.
    - SMS izni %70, e-posta izni %80. Telefonu ya da e-postası olmayan alıcılar %5.
    - Sepete ekleme %55 olasılıkla (1–4 olay), satın alma %40 olasılıkla (1–3 olay).
- **Claude'un notu:**
  - Referans tarihiyle iki saat kavramı oluşuyor. Referans tarihi yalnızca örnek olayların üretiminde ve kitle zaman
    pencerelerinde (Aşama 5) kullanılır. Kuyruk, retry, hız sınırı, kayıt zamanları ve izin değişiklikleri gerçek
    saatle çalışır. Arayüz kitleyi gösterirken referans tarihini de göstermeli; yoksa "bugün" ile karışabilir.
  - Seed yalnızca eksikleri eklediği için, seed kodunda sonradan yapılan değişiklikler var olan kayıtlara yansımaz.
    Örneğin B-3 için farklı dillerde alıcılar gerektiğinde ayrı bir adımla eklenecek. Bütün veriyi ve referans
    tarihini yeniden üretmek için `make destroy && make up`.
- **Durum:** Uygulandı, doğrulandı (PLAN Aşama 4 kanıtı). Kitle pencerelerinin referans tarihine göre
  hesaplanması: seçildi, doğrulanacak (Aşama 5).

## 13. Kitle kuralı ve sayımı (T-20; Aşama 5, Ö-01)

- **Karar (kullanıcı):**
  - Kural şunları ifade edebilir: şehir; son N günde sepete ekleme ya da alışveriş yapmış olma veya olmama. Şehir ve
    gün sayısı değişebilir.
  - Kuraldaki bütün koşullar sağlanmalıdır.
  - Hatalı ya da desteklenmeyen bir koşul atlanmaz, kural reddedilir. Boş bir kural herkesi seçmez, reddedilir.
  - Sorgular parametrelidir.
  - Sonuç; eşleşen, ulaşılabilir, SMS ve e-posta sayılarını ve demo referans tarihini ayrı ayrı döndürür.
  - Zaman penceresinin başı dahil, sonu hariçtir.
  - Telefonu ya da e-postası boş (ya da yalnızca boşluk) olan kişi o kanaldan ulaşılabilir sayılmaz; diğer kanalı
    doluysa o kanaldan sayılır.
  - Test edilebilecek davranışlara, birbirini tekrar etmeyen testler eklenir.
- **Gerekçe:**
  - İhtiyaç kullanıcının ifadesiyle: "İstanbul'da son 30 günde sepete ürün ekleyip alışveriş yapmayanları tespit
    edebilmemiz lazım; şehir ve gün sayısı değişebilmeli; son 7 günde alışveriş yapanlar gibi şeyler de
    desteklenmeli."
  - Kuralın backend'de doğrulanması ve SQL olarak çalıştırılmaması şartnamenin maddesidir (R-03).
  - Diğer maddelerin gerekçesi konuşulmadı.
- **Ek kararlar (Claude, Aşama 5):**
  - Kural biçimi `{"conditions": [...]}`. Koşul türleri:
    - `city`: `equals` alanıyla.
    - `activity`: `event` (`cart_add` / `purchase`), `happened` (true / false) ve `within_days` (1–365) alanlarıyla.

    Bir kuralda en fazla 10 koşul olabilir.
  - Doğrulama tek bir yerde (`App\Audience\SegmentRule::fromArray`), Laravel Validator ile yapılır. Hem HTTP
    isteği hem ileride Claude'un çıktısı bu yoldan geçecek.
  - Desteklenmeyen anahtarlar, kuralda ya da bir koşulda olsun, adıyla birlikte reddedilir. Yok sayılsalardı (örneğin
    `negate`) kuralın anlamı sessizce değişirdi.
  - Değerler katı doğrulanır: `within_days` gerçek bir tam sayı, `happened` gerçek bir boolean olmalıdır. `"7"`,
    `7.5` ya da `"yes"` dönüştürülmez, reddedilir.
  - Şehir, alıcıların yaşadığı şehirlerden biri olmalıdır; "Istanbul" gibi bir yazım hatası sessizce 0 kişi
    döndürmesin diye. Eşleşme birebirdir.
  - Olay koşulları `EXISTS` / `NOT EXISTS` alt sorgularıdır; aynı pencerede birden fazla olayı olan kişi bir kez
    sayılır. Bütün sayılar tek bir sorguda hesaplanır.
  - Bir kanal, izin varsa ve adreste en az bir boşluk olmayan karakter varsa ulaşılabilirdir. Bu tanım tek bir
    yerde, `AudienceCounter::SMS_REACHABLE` ve `EMAIL_REACHABLE` sabitlerinde durur; gönderim (Aşama 8) de bunları
    kullanacak.
  - Endpoint: `POST /api/audience/count` (gövde `{"rule": …}`). Yanıt
    `{"data": {"matching", "reachable", "sms", "email", "reference_date"}}`; geçersiz kural 422 döner.
  - Aşama 4'teki geçici SQL yardımcısı kaldırıldı; testler artık gerçek kitle motorunu kullanıyor.
- **Claude'un notu:**
  - Yalnızca "ve" desteklenir. "İstanbul ya da Ankara" gibi "veya" içeren bir brief bu biçimle ifade edilemez. Claude
    böyle bir durumda varsayımını açıkça söylemeli (Ö-07, Aşama 9).
  - Şehir eşleşmesi birebir olduğu için Claude'a geçerli şehirlerin listesi verilmeli (Aşama 6 ve 9).
  - Hata mesajları şimdilik Laravel'in varsayılan İngilizce mesajları; arayüz dili Ö-27'de konuşulacak.
- **Durum:** Uygulandı, doğrulandı (PLAN Aşama 5 kanıtı).

## 14. Desteklenmeyen istekler (T-21; Aşama 6, Ö-07'nin bir kısmı)

- **Karar (kullanıcı):** Desteklemediğimiz bir istek gelirse koşullar değiştirilip devam edilmez. Neyin
  desteklenmediği anlaşılır bir hatayla belirtilir; kullanıcı isteğini düzenleyip yeniden gönderir. Bunun için yeni bir
  soru-cevap akışı kurulmaz.
- **Gerekçe:** "Kullanıcı isteğini düzenleyebilsin."
- **Claude'un notu:** Kural tarafında desteklenmeyen bir koşul zaten reddediliyor (§13). Modelin desteklenmeyen
  isteği nasıl bildirdiği §15'te. Belirsiz brief'te varsayımların gösterilmesi Ö-07'de açık kalıyor (Aşama 9).
- **Durum:** Uygulandı, doğrulandı (PLAN Aşama 6 kanıtı: desteklenmeyen istekte kural, kitle ve içerik üretilmiyor).
  Gerçek Claude ile: seçildi, doğrulanacak (Aşama 9).

## 15. İçerik üretimi ve mock LLM (Aşama 6; Ö-02, Ö-04, Ö-05, Ö-06, Ö-24, Ö-26, Ö-27)

- **Karar (kullanıcı):**
  - **Mock (Ö-24):** Mock LLM, uygulamanın resmî SDK üzerinden gerçek API'ye bağlanır gibi bağlandığı sahte Claude
    servisidir ve normal Docker kurulumuna dahildir. Gerçek Claude'a geçişte bu servisin yerini gerçek API alır.
  - **Mock'un yanıtları:** Mock her brief'e aynı kampanyayı döndürmez; İstanbul, Ankara ve son 7 günde alışveriş
    yapanlar gibi birkaç belirli örneği destekler. Diğer brief'lerde bu isteği desteklemediğini açıkça söyler. Bunun
    için doğal dil işleyen bir motor yazılmaz.
  - **İki çağrı (Ö-02):** Segment ve içerik ayrı model çağrılarıyla üretilir. Önce segment kuralı alınır, backend'de
    doğrulanır, kitle hesaplanıp gösterilir; içerik üretimi ondan sonra başlar. Kural geçersizse ya da istek
    desteklenmiyorsa içerik çağrısı yapılmaz.
  - **Hatalı çıktı (Ö-04):** Otomatik düzeltme turu şimdilik yok. Hata kullanıcıya gösterilir, kullanıcı yeniden
    üretir.
  - **Değişkenler (Ö-06):** `{{first_name}}`, `{{last_name}}` ve `{{city}}`; bilinmeyen değişken reddedilir.
    Mesajda kullanılan bir değişkenin değeri bir alıcıda boşsa yedek metin uydurulmaz: eksik alan ve etkilenen kişi
    sayısı gösterilir, bu durum hata sayılmaz.
  - **Limitler ve karakter sayımı (Ö-05):** SMS en fazla 160, e-posta konusu en fazla 80 karakter; limitler değerler
    yerleştirildikten sonra kontrol edilir. Türkçe karakterler ve emojiler doğru sayılır. Ekran ve backend aynı
    örneklerde aynı sonucu verir; son kontrol backend'dedir.
  - **Yarım üretim ve eski yanıt:** Yarım ya da hatalı üretim başarılı görünmez. Yeni üretim başlatıldığında önceki
    üretimin yanıtı yenisini bozmaz.
  - **Dil (Ö-27):** Arayüz ve üretilen içerik şimdilik Türkçe.
  - **Vitest (Ö-26):** Frontend testleri için eklenir.
- **Gerekçe:**
  - Mock'un yeri: sonradan gerçek Claude API ile yer değiştirecek olması.
  - Mock'un yanıtları ve iki çağrı: kullanıcının ifadeleri ("mock her briefe aynı İstanbul kampanyasını
    döndürmesin", "hedef geçersiz veya desteklenmiyorsa içerik çağrısı atmayalım").
  - Limitler R-06'dan, değişkenler R-07'den ("`{{first_name}}` gibi"); desteklenmeyen istekte koşulların
    değiştirilmemesi §14'ten.
  - Otomatik düzeltme turunun olmaması, boş değerde yedek metin kullanılmaması, dil ve Vitest için gerekçe
    konuşulmadı.
- **Ek kararlar (Claude, Aşama 6):**
  - `POST /api/generations` (gövde `{"brief": …}`, en fazla 2.000 karakter) tek bir NDJSON yanıtıdır; iki model
    çağrısı bu yanıtın içinde sırayla yapılır. Olaylar:
    - `audience`: doğrulanmış kural, kuralın okunur açıklaması ve kitle sayıları (§13'teki dört sayı ve demo tarihi).
    - `delta`: içerik metninden bir parça; `field` hangi alana ait olduğunu söyler (`sms.text`, `email.subject`,
      `email.body`).
    - `done`: doğrulanmış taslak ve kontrol sonuçları (değerler yerleşince en uzun hal, eksik değerler).
    - `error`, `code` ile: `unsupported` (desteklenmeyen istekler ve nedenleri), `invalid_output` (şemaya uymayan
      yanıt, geçersiz kural, tanımsız değişken ya da limit aşımı; sorunların listesiyle), `incomplete` (yanıt yarıda
      kaldı), `unavailable` (modele ulaşılamadı).

    Yalnızca `done` başarıdır (§5).
  - Segment çağrısı akışsız, içerik çağrısı akışlıdır.
  - Modelin JSON çıktıları:
    - Segment: `{"status": "ok", "rule": {…}}` (kural biçimi §13) ya da
      `{"status": "unsupported", "unsupported": [{"request": …, "reason": …}]}`.
    - İçerik: `{"sms": {"text": …}, "email": {"subject": …, "body": …}}`.

    Eksik ya da fazladan alan, yanlış tip ve boş metin reddedilir. `unsupported` yanıtının yanında bir kural gelirse
    yanıt geçersiz sayılır; kural hiçbir durumda kullanılmaz.
  - İçerik akarken model JSON'u henüz tamamlanmamıştır. Backend onu toleranslı bir okuyucuyla izler ve yalnızca üç
    metin alanının çözülmüş halini `delta` olarak gönderir; bir kaçış dizisi (`\"`, `ş`) ya da bir emojinin iki
    yarısı ayrı parçalara düşse de ekrana bozuk karakter gitmez. Yanıt bitince JSON katı biçimde ayrıştırılır;
    geçerli taslak yalnızca `done` ile gelendir.
  - Karakter sayımı: metin Unicode NFC biçimine getirilir ve görünen karakter (grapheme) sayılır; backend'de PHP
    `intl` (`grapheme_strlen`), ekranda `Intl.Segmenter`. İkisi aynı örnek dosyasıyla
    (`tests/Fixtures/text-length.json`) test edilir.
  - Değişken sözdizimi `{{ad}}`; parantez içindeki boşluk serbest. Listede olmayan bir ad, kapanmamış `{{` ya da
    eşi olmayan `}}` reddedilir.
  - Limitler, ilgili kanaldan ulaşılabilen her alıcının değerleri yerleştirilerek ölçülür (SMS için SMS'le, konu
    için e-postayla ulaşılabilenler). En uzun hal ve limiti aşan alıcı sayısı bildirilir. Kanalda ulaşılabilen alıcı
    yoksa değişkenler boş kabul edilerek ölçülür. Eksik değerler de aynı kanal kitlesinde sayılır.
  - Mock, örnek brief'leri birebir metin eşleşmesiyle tanır (büyük/küçük harf ve boşluk farkı önemsiz). Örneğe bir
    kelime eklemek onu tanınmaz yapar; böylece mock fazladan bir koşulu sessizce atlayamaz. Örnekler ve hata
    durumlarını elle denemek için işaretler README'dedir.
  - Bu aşamada üretim her zaman sahte servise bağlanır; `.env`'de gerçek bir key olsa da kullanılmaz. Testlerde
    sahte servisin adresi çözülemeyen bir adrestir; sahte transport kurmayı unutan bir test ağa çıkamaz, hata verir.
  - Yeni üretim başlayınca önceki istek iptal edilir ve ekran yalnızca son üretimin olaylarını işler. Aşama 3'teki
    composable'da eski üretimin iptal hatası yeni üretimin durumunu ezebiliyordu; bu düzeltildi.
- **Claude'un notu:**
  - Gerçek Claude'da çıktı biçimini sağlamak için structured output (`output_config.format`) Aşama 9'da
    değerlendirilebilir; backend doğrulaması her durumda kalır.
  - GSM-7 / UCS-2 segment hesabı yapılmıyor (U-02).
  - Kural doğrulamasının ayrıntı mesajları (Aşama 5, Laravel'in varsayılanları) İngilizce; ekranda Türkçe bir
    başlığın altında teknik ayrıntı olarak görünüyor. Ö-28'de ele alınabilir.
  - Vitest için somut ihtiyaç: eski üretimin geç gelen yanıtını ve `done` gelmeden biten akışı tarayıcı olmadan test
    etmek.
- **Durum:** Mock LLM ile uygulandı, doğrulandı (PLAN Aşama 6 kanıtı). Gerçek Claude ile aynı akış: seçildi,
  doğrulanacak (Aşama 9).

## 16. Kampanya kaydı, düzenleme, önizleme, onay ve erişim (Aşama 7; Ö-06, Ö-08, Ö-09, Ö-18, Ö-20, Ö-28)

- **Karar (kullanıcı):**
  - Taslak kaydedilir; sayfa yenilenince kaybolmaz.
  - SMS ve e-posta düzenlenebilir ve örnek bir alıcıyla önizlenebilir.
  - Onay, görülen kitleye ve son kaydedilmiş metne ait olur.
  - Onay, ekranda incelenen alıcılara ve kanallarına bağlıdır. Arada alıcılar, kanal izinleri ya da önizlemeyi
    etkileyen bilgiler değişirse onay sessizce verilmez; güncel hal gösterilir ve yeniden inceleme istenir.
    Güncel kitle incelendikten sonra onay yeniden verilebilir.
  - Onaylanan kitle saklanır; gönderim ona bağlanır (Ö-09).
  - Yarım ya da geçersiz bir taslak, kaydedilmemiş değişiklik varken ve ulaşılabilir alıcı yokken onay verilmez.
  - İki sekme birbirinin değişikliğini ezmez; benzer uç durumlara dikkat edilir.
  - Uygulamaya localhost'tan erişilir; başka bir site kayıt ya da onay işlemi başlatamaz.
- **Gerekçe:** Kullanıcı bunları istenen davranış olarak verdi ("sayfa yenilenince kaybolmasın", "iki sekme
  birbirinin değişikliğini ezmesin", "başka site kayıt onay işlemi başlatamasın"); ayrıca bir gerekçe konuşulmadı.
  Kitle için kullanıcının gerekçesi: yalnızca kişi sayısını karşılaştırmak yetmez, sayı aynı kalırken kişiler
  değişmiş olabilir. Onaylanan kitlenin saklanması gönderimin ona bağlanması içindir. İnsan onayı R-08'den gelir
  ("Claude önerir, son kararı insan verir").
- **Ek kararlar (Claude, Aşama 7).** Kullanıcıya uygulamadan önce kısaca anlatıldı; ayrıntıları ayrıca
  konuşulmadı.
  - **Veri.**
    - `campaigns`: brief, doğrulanmış kitle kuralı, durum (`draft` / `approved`), son revizyonun numarası,
      onaylanan revizyon ve onay zamanı. Kural kampanya kaydedildikten sonra değişmez.
    - `campaign_revisions`: her kayıt yeni bir revizyondur (SMS, konu, gövde; kaynak: `generated` ya da `edited`).
      Revizyonlar değişmez; `(campaign_id, number)` benzersizdir.
    - `campaign_audiences`: ekranda gösterilen her kitle hali, kişi kişi (aşağıda "Kitle sürümü"). Değişmez;
      `(campaign_id, version)` benzersizdir. `campaigns.approved_audience_id` onaylanan hali gösterir.
  - **Kayıt anı.** Üretim `done` ile bitince sunucu taslağı yeni bir kampanyanın 1. revizyonu olarak kaydeder;
    `done` olayı kampanya numarasını taşır ve ekran `/campaigns/{id}` adresine geçer. Hatayla ya da yarıda biten
    üretim hiçbir şey kaydetmez. Art arda iki üretimde ilki iptal edildiği için kaydedilmez; tamamlanan her üretim
    ayrı bir kampanyadır (ON-8).
  - **Endpoint'ler:**
    - `GET /api/campaigns`: son 20 kampanya.
    - `GET /api/campaigns/{id}[?audience_since=v]`: son revizyon, kitle, sürümü ve sayıları (her açılışta güncel
      veriyle), son revizyonun kontrolleri, onaylanabilirlik, önizleme için kitleden 10 kişi (ulaşılabilirler önce)
      ve onaylıysa onaylanan kitlenin sayıları. `audience_since` ekranın incelediği sürümdür; kitle o sürümden
      farklıysa `audience.changes` neyin değiştiğini verir.
    - `POST /api/campaigns/{id}/revisions` `{base_revision, sms, email}`: düzenlemeyi `base_revision + 1` olarak
      kaydeder (201). Metin değişmediyse yeni revizyon oluşturmaz (200).
    - `POST /api/campaigns/{id}/preview` `{recipient_id, sms, email}`: ekrandaki (kaydedilmemiş olabilecek) metni
      kitlenin tamamına karşı kontrol eder ve seçilen kişinin değerleriyle doldurur. Metin kaydetmez. Yanıt
      hesapladığı kitlenin sürümünü (`audience_version`) taşır.
    - `POST /api/campaigns/{id}/approval` `{revision, audience_version}`: onay.

    Reddedilen kayıt ve onay `{message, code, errors?, campaign}` döner. `campaign`, kampanyanın o anki hâlidir;
    ekran bununla güncel hali gösterir. Kodlar:
    - 409 `stale_revision`: istenen revizyon artık son revizyon değil.
    - 409 `already_approved`: kampanya zaten onaylı.
    - 409 `audience_changed`: kitle, onay isteğinin adını verdiği sürümden farklı. `campaign.audience.changes`
      o sürümden bu yana neyin değiştiğini verir.
    - 422 `invalid_draft`: taslak kontrolden geçmiyor; hatalar alan bazında (`sms.text`, `email.subject`,
      `email.body`).
    - 422 `no_reachable_recipients`: kitlede ulaşılabilen kimse yok.
  - **Tek kontrol.** Modelin taslağı, her düzenleme, canlı önizleme ve onay aynı `DraftChecker` kontrolünden
    geçer: boş metin, değişkenler ve değerler yerleşince 160 / 80. Boş metin kontrolü bu aşamada eklendi.
  - **Onay şartları.** Hepsi aynı transaction'da, kampanya satırı kilitliyken kontrol edilir:
    - kampanya taslak durumunda;
    - istenen revizyon son kaydedilen revizyon;
    - kitle, istenen sürümle birebir aynı;
    - o revizyon bugünkü verilerle kontrolden geçiyor;
    - kitlede SMS ya da e-postayla ulaşılabilen en az bir kişi var.

    Kitle bir kez okunur; sürüm karşılaştırması, metin kontrolü ve saklanan kişiler aynı okumadan gelir. Onay
    geçerse o kitle hali kampanyaya bağlanır.
  - **Kitle sürümü.** Kural kampanya kaydedildikten sonra değişmez, ama kurala uyan kişiler ve bilgileri
    değişebilir. Bu yüzden kitlenin o anki hali bir sürümle tanımlanır. Sürüm, kitledeki herkes için şu alanların
    SHA-256 özetidir:
    - kişi;
    - SMS'le ve e-postayla ulaşılabilirlik (izin ve adres);
    - ulaşılabilen kanalın adresi;
    - ad, soyad ve şehir.

    Ulaşılamayan kanalın adresi sürüme girmez, çünkü hiçbir şeyi değiştirmez. Kişiler değişirse sürüm de değişir,
    sayılar aynı kalsa bile. Gösterilen her hal kişi kişi saklanır. Kitle değişince ekran, incelenen hal ile güncel
    hal arasındaki farkı alır: girenler, çıkanlar ve bilgisi değişenler (alan bazında). Listelerde en çok 20'şer
    kişi gösterilir, toplamlar her zaman verilir.
  - **Eşzamanlılık.** Kayıt ve onay önce kampanya satırını kilitler (`SELECT … FOR UPDATE`). Aynı kampanyaya
    gelen iki istek sırayla işlenir: iki onaydan biri geçer, aynı revizyon üzerindeki iki kayıttan biri kaydedilir.
    `(campaign_id, number)` benzersiz kısıtı ikinci bir güvencedir.
  - **Ekran.**
    - Düzenleyicinin dayandığı revizyon, sunucunun bildirdiği son revizyondan ayrı tutulur. Başka bir sekmenin
      kaydettiği revizyon, kaydedilmemiş değişikliklerin sessizce yeni tabanı olmaz. Çakışmada kullanıcı "güncel
      hali yükle" ya da "benim metnimle devam et" seçer.
    - Kaydedilmemiş değişiklik yoksa ekran son revizyona geçer.
    - Sekme yeniden görünür olunca kampanya tekrar okunur.
    - İncelenen kitle sürümü, sunucunun bildirdiği son sürümden ayrı tutulur. İlk açılışta gösterilen kitle
      incelenmiş sayılır. Sonrasında ekran kitleyi kendiliğinden incelenmiş saymaz: kayıt, geri alma ya da yeni
      revizyona geçiş bunu değiştirmez. Kitle değişince fark paneli açılır ve onay kapanır. Kullanıcı
      "Değişiklikleri ve güncel kitleyi inceledim" deyince onay yeniden açılır.
    - Ekran değişikliği üç yerden öğrenir: farklı sürüm bildiren önizleme, sekmeye dönüşte yapılan okuma ve
      reddedilen onay.
    - Onay düğmesi kapalıyken nedenleri listelenir: zaten onaylı, taslak geçersiz, ulaşılabilir alıcı yok, kitle
      değişti, kaydedilmemiş değişiklik, çakışma, işlem sürüyor.
    - Kaydedilmemiş değişiklikle sayfadan çıkarken tarayıcı uyarır.
  - **Önizleme (Ö-06).** Metin sunucuda, gönderimde de kullanılacak `MessageTemplate::render` ile doldurulur.
    Değeri boş bir değişken boş kalır. Önizlenen kişi kampanyanın kitlesinde olmalıdır.
  - **Karakter sayaçları (Ö-28).** Şablon uzunluğu yazarken anında görünür. Değerler yerleşince en uzun hal ve
    alan bazında hatalar önizlemeyle birlikte, 300 ms beklemeden sonra gelir.
  - **Erişim (Ö-18).**
    - Docker portu yalnızca `127.0.0.1`'e bağlanır (uygulama ve Vite).
    - API'de `SameOriginApi` middleware'i:
      - İstek güvenilen bir host'a gelmeli: `APP_URL`'in kendisi, ayrıca aynı portta `localhost` ve `127.0.0.1`.
        Bu, DNS rebinding'e karşıdır.
      - Yazma isteklerinde `Sec-Fetch-Site` yalnızca `same-origin` olabilir ve `Origin` güvenilen bir origin
        olmalıdır. Başka bir porttaki localhost uygulaması da reddedilir.
      - Gövde JSON olmalıdır. Düz bir HTML formu JSON gönderemez; JSON gönderen başka bir origin'in `fetch`
        isteği CORS preflight'ına takılır ve uygulama CORS izni vermez (§1).
    - Giriş yok: tek pazarlamacı varsayıldı ve kullanıcı erişimi localhost'la sınırladı.
  - **Vue Router (Ö-20).** Kampanya sayfasının kendi adresi var: yenilenince ya da ikinci sekmede açılınca aynı
    kampanya gelir. Ana sayfada son kampanyalar listelenir.
- **Claude'un notu:**
  - Kitle sürümüne yalnızca kanalı, adresi ya da mesaj metnini değiştiren alanlar girer. `locale` bugün mesajı
    etkilemediği için dahil değil. Mesajı etkileyen yeni bir alan eklenirse sürüme de eklenmeli.
  - Gösterilen her kitle hali saklandığı için kampanya okuma isteği de yazma yapabilir. Kayıt yalnızca yeni bir
    hal görüldüğünde olur. Veri sık değişirse tablo büyür; temizlik eklenmedi.
  - Saklanan onaylı kitle onay anındaki halidir. Gönderim anında iznin yeniden kontrol edilip edilmeyeceği Ö-14'tür
    (Aşama 8).
  - `Origin` ya da `Sec-Fetch-Site` göndermeyen istemciler (curl, testler) kabul edilir. Bunlar tarayıcı değildir;
    bir ziyaretçinin tarayıcısı üzerinden istek taşıyamazlar.
  - İstemci bağlantıyı `done`'dan hemen önce keserse, sunucuda kimsenin görmediği bir taslak kampanya kalabilir.
    Yalnızca taslaktır, onaylanmamıştır ve listede görünür.
  - Bulunan hata: adresi olmayan bir kişide ulaşılabilirlik ifadesi `false` yerine `NULL` veriyordu ve azalan
    sıralamada `NULL` başa geçiyordu. Önizleme listesinde ulaşılamayan kişi ilk sıraya çıkıyordu; düzeltildi.
    Sayımlar etkilenmiyordu (`filter` içinde `NULL` sayılmaz).
- **Durum:** Uygulandı, doğrulandı (PLAN Aşama 7 kanıtı). Onayın gönderimi başlatması Aşama 8'de.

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
