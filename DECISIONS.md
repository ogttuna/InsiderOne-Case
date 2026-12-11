# Kararlar

Verilmiş kararlar. `T-xx` kimlikleri [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md) §10'daki dizine karşılık gelir.
Tasarım konularının dizini REQUIREMENTS §11'de (`Ö-xx`), uygulanan kararların gerekçeleri ve kanıtları buradadır.

Kayıtlardaki alanlar:

- **Karar:** Ne kararlaştırıldığı ve kimin karar verdiği (kullanıcı ya da kurulum sırasında Claude).
- **Gerekçe / dayanak:** Belgelenmiş kullanıcı gerekçesi veya şartnamenin ilgili maddesi. Teknik açıklamalar ayrı notlarda
  yer alır; kullanıcıya söylemediği bir gerekçe atfedilmez.
- **Claude'un notu:** Claude'un teknik çıkarımı ya da önerisi. Ortak bir gerekçe değildir.
- **Durum:** Uygulama ve doğrulama sonucu, tarihi ve ilgili kanıt; ölçülmeyen sınırlar ayrıca belirtilir.

Başlangıç kararları 2026-12-01'de alındı; sonraki kararlar ve değişiklikler ilgili bölümlerde açıklanır.

## 1. Uygulama mimarisi (T-01, T-02, T-14)

- **Karar (kullanıcı):**
  - Tek bir Laravel 13 / PHP 8.4 uygulaması.
  - Vue 3 + TypeScript SPA ile JSON API aynı repoda ve aynı origin'den sunulur.
  - Web (`app`) ve queue worker (`queue`) aynı kodu kullanan ayrı süreçlerdir.
  - Mock provider uygulamanın dışında, ayrı bir HTTP servisidir.
  - Sorumluluklar ayrılır, controller'lar ince tutulur ve gereksiz katman eklenmez.
- **Gerekçe (kullanıcı; 2026-12-04'te tamamlandı):**
  - Laravel: doğrulama, kuyruk ve test altyapısı hazır gelir.
  - TypeScript: arayüzdeki veri hataları erken yakalanır. Vue şartnamenin frontend şartıdır (R-24).
  - Aynı origin: "ayrı frontend deployment gerekmiyor".
  - Ayrı worker: gönderim tarayıcıdan bağımsız sürer.
  - Ayrı HTTP servisi olarak mock provider: bağlantı ve sağlayıcı hataları gerçekten denenebilir.
  - Sorumlulukların ayrılması (kullanıcı, 2026-12-11'de netleştirildi): kitle, içerik ve gönderim kodunu ayrı
    test edebilmek; gereksiz katmanlarla projeyi büyütmemek.
- **Ek karar (Claude, kurulum sırasında):** CORS kapalı (`config/cors.php` → `paths: []`).
- **Claude'un notu:** Aynı origin'den sunulan bir SPA'nın CORS'a ihtiyacı yoktur. CORS açık bırakılırsa başka
  siteler, kullanıcının tarayıcısı üzerinden state değiştiren endpoint'leri çağırabilir.
- **Durum:**
  - Uygulama, SPA kabuğu ve CORS ayarı: uygulandı, doğrulandı (AL-1 – AL-3, AL-6).
  - Ayrı worker: uygulandı, doğrulandı. Worker işleri işliyor ve çöken bir worker'ın işi başka bir worker'a geçiyor
    (Aşama 2 deneyi); gönderim tarayıcı kapansa da sürüyor (PLAN Aşama 8 kanıtı, `delivery.spec.ts`).
  - Mock provider: uygulandı, doğrulandı (PLAN Aşama 8, 10 ve 11 kanıtı; §17–§19).

## 2. Veritabanı: PostgreSQL (T-03)

- **Karar:** PostgreSQL (kullanıcı). Sürüm 18 olarak seçildi ve kuyruk, cache ile session da Laravel'in database
  sürücüleriyle aynı veritabanında tutulur (Claude, kurulum sırasında).
- **Gerekçe (kullanıcı, 2026-12-04):** Veri ilişkiseldir; transaction'lar ve benzersizlik kuralları gerekir.
- **Durum:** Uygulandı, doğrulandı (AL-5).

## 3. Kuyruk: database queue, işler tekrar çalışabilir (T-04, T-15)

- **Karar (kullanıcı):**
  - Laravel database queue kullanılır.
  - Bir kuyruk işi birden fazla kez çalışabilir. Engellenecek olan, aynı mesajın provider'a ikinci kez
    gönderilmesidir.
  - Atomiklik deneyinde kayıt ve iş, aynı açık PostgreSQL bağlantısı üzerinden aynı transaction'da yazılır.
- **Gerekçe:**
  - Database queue (kullanıcı, 2026-12-04): ek bir servis kurmadan onay ve kuyruk işi aynı transaction'da tutulur.
  - Engellenecek olan şey şartnamenin "aynı kişiye aynı mesaj iki kez gitmez" maddesidir (R-11).
- **Aşama 2 bulguları** (`tests/Experiments/worker-crash.sh`):
  - SIGKILL ile ölen bir worker'ın işi rezerve durumda kalır ve `retry_after` dolunca başka bir worker'a verilir.
    Deneyde bu 6,1 sn sürdü (`retry_after` = 6 sn).
  - İşin gerçekten yeniden çalışması, izin verilen deneme sayısına bağlıdır. `tries=3` ile iş 2. denemede
    tamamlandı. `tries=1` ile (`queue:work` varsayılanı; deneyde kullanılan ayar) iş çalıştırılmadan
    `MaxAttemptsExceededException` ile `failed_jobs`'a düştü.
- **Claude'un notu:**
  - Atomiklik, kuyruğun uygulamayla aynı bağlantıyı kullanmasına (`DB_QUEUE_CONNECTION` boş) ve job'un commit'e
    ertelenmemesine (`after_commit: false`) dayanır; bunlardan biri değişirse `QueueAtomicityTest` başarısız olur.
  - Çökmeden sonra da tamamlanması gereken işler için deneme sayısı açıkça ayarlanmalı. `retry_after` işin en uzun
    süresinden büyük olmalı; değilse hâlâ çalışan bir iş ikinci bir worker'a verilebilir.
- **Güncel uygulama:** `SendMessage` kendi `$tries = 0` ayarıyla işin kuyrukta yeniden çalışmasına izin verir;
  dış gönderimin deneme bütçesi ve 60 dakikalık son süresi mesaj üzerinde izlenir (§18). Tekrar gönderim koruması
  da karara bağlandı: sabit mesaj anahtarı, veritabanı benzersizlik kuralları ve provider'ın kalıcı kabul kaydı
  birlikte kullanılır (§17–§18; Ö-10, Ö-11, Ö-12).
- **Durum:**
  - Atomiklik: uygulandı, doğrulandı (Aşama 2, `QueueAtomicityTest`; negatif kontrolle).
  - Çöken worker'ın işinin başka bir worker'a geçmesi: doğrulandı (Aşama 2 deneyi).
  - Tekrar gönderim koruması: uygulandı, doğrulandı (PLAN Aşama 8 ve 10 kanıtı; §17, §18).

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
- **Durum:** Geçerli. `fetch` ile stream okuma: uygulandı, doğrulandı (PLAN Aşama 3 kanıtı, §5;
  `useNdjsonStream.test.ts`). Vue Router Aşama 7'de, kampanya sayfasının adresi için eklendi (§16).

## 5. Stream ve canlı takip (T-06, T-07, T-17)

- **Karar (kullanıcı):**
  - AI içeriği gerçekten stream edilir. Gönderim dashboard'u 1–2 sn aralıkla polling yapar ve gönderim terminal
    duruma gelince durur.
  - Stream protokolü NDJSON'dır (Aşama 3, Ö-03).
  - Bağlantı koparsa ekran "tamamlandı" demez, hata gösterir.
  - Deneyler gerçek API'ye para harcamadan yapılır: yerel bir sahte Claude servisi gerçek API gibi yanıt verir ve
    yanıt resmî SDK'dan geçip uygulamaya ve ekrana ulaşır.
- **Gerekçe:** Stream için şartnamenin "ekrana stream edilerek akar" maddesi (R-05). Polling için: "başlangıçta
  yeterli". Sahte servis için: para harcamamak ve SDK yolunu da denemek. NDJSON için (kullanıcı,
  2026-12-11'de netleştirildi): kitle, akan metin ve hata olaylarını aynı bağlantıda, satır satır kolayca işlemek.
- **Ek kararlar (Claude, Aşama 3):**
  - Her NDJSON satırı bir olaydır: `delta` (metin parçası), `done` (yanıt tamamlandı) ya da `error`. Bir yanıt ancak
    SDK `message_stop` olayını iletmişse `done` ile biter; başka her bitiş `error` olur. İstemci de `done` gelmeden
    biten bir bağlantıyı başarısız sayar. Boş satır olay taşımaz ve okuyucular onu atlar; Aşama 9'dan beri model
    çalışırken bağlantıyı yoklamak için yazılır (§20).
  - Sahte Claude servisi gerçek API'nin SSE olaylarını üretir. Aşama 6'da mock LLM olarak normal kuruluma alındı
    (§15).
  - Deney endpoint'i yalnızca `local` ve `testing` ortamlarında açıktı ve her zaman sahte servise bağlanıyordu.
    Aşama 6'da gerçek üretim akışı gelince kaldırıldı.
- **Claude'un notu:** `artisan serve` yanıtı `Connection: close` ile ve uzunluk bilgisi olmadan gönderiyor. Bu yüzden
  HTTP düzeyinde normal bitiş ile kopma ayırt edilemiyor; `done` olayı bu yüzden gerekli. Sahte servisle SDK'nın
  HTTP katmanında çalışma deneyi, Ö-24 (mock LLM'in bağlanacağı katman) kararına veri sağladı; sahte HTTP servisi
  Aşama 6'da seçilip normal kuruluma alındı (§15).
- **Durum:**
  - Stream hattı (sahte servis, SDK, NDJSON, tarayıcı): uygulandı, doğrulandı (PLAN Aşama 3 kanıtı).
  - Gerçek Claude stream'i: uygulandı, doğrulandı (2026-12-03, gerçek anahtarla tek deneme: ilk metin 5,2 sn'de
    ekrandaydı; PLAN Aşama 9 kanıtı).
  - Polling: uygulandı, doğrulandı (PLAN Aşama 8 ve 12 kanıtı: takip ekranı `done`'da durur, ağ hatasında sürer).

## 6. Geliştirme ortamı: Docker Compose (T-11)

- **Karar (Claude, kurulum sırasında):**
  - Her şey Docker'da çalışır. Kaynak kod bind-mount edilir ve konteynerler host kullanıcısının UID/GID'iyle
    çalışır.
  - Entrypoint bağımlılıkları, `.env` dosyasını ve `APP_KEY`'i hazırlar. Migration ve seed'i yalnızca `app`
    servisinin başlangıç komutu çalıştırır (§12).
  - Asset'ler tek seferlik build ile üretilir; HMR için `make vite` kullanılır.
  - Web sunucusu `php artisan serve`, 4 worker ile (`--no-reload`).
- **Gerekçe:** Şartname `docker compose up` ile tek komutla kurulum ister (R-26). Makinede PHP kurulu değildi.
- **Karar (kullanıcı, Aşama 3, Ö-19):** Demo, mevcut `artisan serve` sunucusuyla çalışır.
- **Gerekçe (Ö-19):** Kullanıcı mevcut demo sunucusunu değiştirmeye ihtiyaç görmedi.
- **Claude'un notu:** 4 worker, uzun süren bir stream'in diğer istekleri bloklamaması için seçildi. Aşama 3'te ana
  süreç de istek karşıladığı için eşzamanlı kapasite 5 istek olarak ölçüldü: 5 stream açıkken 6. istek bir stream
  bitene kadar bekliyor. `artisan serve` bir geliştirme sunucusudur; bu ölçüm demo ortamının eşzamanlılık
  sınırını gösterir.
- **Durum:** Kurulum uygulandı, doğrulandı (AL-6, temiz klonda `-d --wait` ile). Stream altında `artisan serve`:
  doğrulandı (PLAN Aşama 3 kanıtı).

## 7. Testler (T-12, T-16)

- **Karar:**
  - PHPUnit testleri ayrı bir PostgreSQL test veritabanında (`campaign_composer_test`) çalışır ve `phpunit.xml`
    boş bir `ANTHROPIC_API_KEY` değerini zorlar (Claude, kurulum sırasında).
  - Uçtan uca bir Playwright akışı yazılır (kullanıcı).
- **Gerekçe:** Testlerin gerçek key olmadan çalışması şartnamenin maddesidir (R-20). Playwright'ın amacı, düzenlenen
  mesajın provider'a ulaştığını kanıtlamaktır.
- **Ek karar (Claude, Aşama 2):** Testler geliştirme veritabanına üç katmanla kapatıldı:
  - Yalnızca test veritabanına bağlanabilen bir test rolü (`docker/postgres/initdb`).
  - `phpunit.xml`'de zorlanan test veritabanı ve rolü.
  - `TestCase` kontrolü (üçüncü turda sıkılaştırıldı, aşağıda).
  Gerçek transaction'ları commit eden testler `DatabaseTruncation` kullanır ve arkalarında satır bırakmaz.
  PHPUnit dışında çalışan deney script'leri (`tests/Experiments/`) aynı korumayı kendileri uygular. Veritabanı
  ayarları açıkça verilir ve cache'lenmiş config yok sayılır. Laravel ile `psql`'in gerçekte bağlandığı veritabanı ve
  rol kontrol edilir. Bunlardan biri test veritabanı ya da superuser olmayan bir rol değilse script hiçbir şey
  yazmadan durur.
- **Gerekçe (ek karar):** Kullanıcının "testlerin geliştirme veritabanına dokunamayacağını güvenceye al" isteği ve
  deney script'inin de bu korumadan geçmesi isteği.
- **Karar (kullanıcı, üçüncü tur, 2026-12-02):**
  - Eski ayarlar testleri yanlış veritabanına yönlendiriyorsa migration, seed, worker ve testler başlamadan durur.
  - Yanlış ayar denemesi geçici bir veritabanında yapılır.
  - İki sekme, kitle değişikliği ve başka origin senaryoları geliştirme verisine yazan tarayıcı kontrolünden izole
    uçtan uca ortama taşınır.
- **Gerekçe:** Testlerin geliştirme verisine dokunmaması kullanıcının ikinci turdaki isteğidir (§17).
- **Ek kararlar (Claude, üçüncü tur).**
  - **PHPUnit.** `TestCase`, Laravel'in gerçekte bağlandığı veritabanını ve rolü `phpunit.xml`'deki değerlerle
    birebir karşılaştırır. Veritabanının adı `_test` ile bitmeli, rol superuser olmamalıdır. Kontrol, uygulama
    oluşturulur oluşturulmaz, migration ve truncate'ten önce yapılır. Önceki sürüm yalnızca `_test` sonekine
    bakıyordu.
  - **Uçtan uca ortam.** Veritabanı sunucusu `cluster_name=campaign-composer-e2e` ile başlar. Veritabanı ayarları
    servislere açıkça verilir ve cache'lenmiş config yok sayılır. `docker/e2e/assert-isolated-database.php`,
    migration, seed ve sunucudan önce, ayrıca her kuyruk worker'ından önce çalışır. Laravel'in gerçekte bağlandığı
    sunucu, veritabanı ve rol beklenenle aynı değilse hiçbir şey başlamadan durur. Veritabanına yazan uçtan uca
    test (`tests/e2e/isolated-database.ts`) ve yük deneyi aynı kontrolü yazmadan önce kendileri yapar.
  - **Deneme.** `tests/Experiments/wrong-database.sh` geçici bir PostgreSQL sunucusu açar ve oraya yönlendiren eski
    ayarları dener: ortam değişkenleri ve kalmış bir config cache'i (uçtan uca `app` ve `queue`), test
    veritabanına benzeyen ama `phpunit.xml`'dekinden farklı bir veritabanı (PHPUnit). Sonunda geçici sunucuda tek
    tablo olmamalıdır.
  - **Tarayıcı senaryoları.** `tests/e2e/campaign.spec.ts` (Playwright). Kitle değişikliği senaryosu kendi
    alıcılarını izole veritabanına yazar ve sonunda siler; bunun için `postgres` (postgres.js) geliştirme
    bağımlılığı eklendi. Başka origin senaryosundaki saldırgan sayfa gerçek bir yerel sunucudan gelir: Chrome,
    `page.route` ile verilen sayfanın yerel adrese isteklerini kendi yerel ağ kontrolüyle durdurduğu için o
    istekler uygulamaya hiç ulaşmıyordu. `tests/Browser/campaign-check.mjs` silindi.
- **Claude'un notu:** Eski komutlarla aynı deneme, düzeltmeden önce geçici sunucuda yapıldı: uçtan uca `app`
  17 tablo ve 6 alıcı yazdı, `queue` worker'ı çalıştı. Eski `TestCase`, adı `_test` ile biten yanlış veritabanında
  17 tablo oluşturdu (PLAN Aşama 8, üçüncü tur).
- **Claude'un notu:** PostgreSQL, testlerin üretimdeki veritabanıyla aynı SQL davranışını görmesi için seçildi.
- **Durum:** Test veritabanı, test rolü, key zorlaması ve deney script'inin koruması uygulandı, doğrulandı (AL-5,
  `TestDatabaseTest`, PLAN Aşama 2 kanıtı). Playwright Aşama 8'de eklendi (§17). Üçüncü turdaki korumalar
  uygulandı, doğrulandı (PLAN Aşama 8, üçüncü tur, 2026-12-02).

## 8. Claude entegrasyonu (T-05)

- **Karar:** Resmî Anthropic PHP SDK (kullanıcı). Key ve model `config/services.php` üzerinden okunur. Varsayılan
  model kurulumda `claude-opus-5-5` idi (Claude); Aşama 9'da kullanıcı kararıyla `claude-sonnet-5-5` oldu (§20).
- **Gerekçe:**
  - Resmî SDK (kullanıcı, 2026-12-04): API istemcisi sıfırdan yazılmaz.
  - Sonnet (kullanıcı, 2026-12-04): maliyet ile kalite arasında denge.
  - Key'in `.env` içindeki `ANTHROPIC_API_KEY` değişkeninden okunması şartnamenin maddesidir (R-21).
- **Claude'un notu:** `claude-opus-5-5` kurulum sırasındaki güncel Opus modeliydi.
- **Durum:** Uygulandı (§20).

## 9. Kod kalitesi araçları (T-13)

- **Karar (Claude, kurulum sırasında):** Pint (Laravel preset), Larastan level 8, `vue-tsc`, ESLint ve Prettier.
  Hepsi `make check` ile çalışır.
- **Dayanak:** Kullanıcının "best practice'lere uygun tanımla" isteği; kullanılan araçlar yukarıda belirtilmiştir.
- **Durum:** Uygulandı, çalıştırıldı (Aşama 0).

## 10. API biçimi (T-10)

- **Karar (kullanıcı):** Kampanya oluşturma, düzenleme, onaylama ve raporlama için açık JSON endpoint'leri
  kullanılır. Doğrulama Laravel'in standart araçlarıyla yapılır.
- **Gerekçe (kullanıcı, 2026-12-04):** Frontend ile backend arasındaki iletişim açık ve test edilebilir kalır.
- **Durum:** Uygulandı, doğrulandı (Aşama 5–17): endpoint listesi README'nin API tablosundadır; her biri feature
  testleriyle sınanır.

## 11. Geliştirme sırası ve çalışma yöntemi

- **Karar (kullanıcı):**
  - Sıra: iki küçük deney (atomik kuyruk, streaming), mock LLM ile uçtan uca kampanya, gerçek Claude ve
    sağlamlaştırma, arayüz, teslim provası.
  - Yetişme sorunu olmazsa dört bonus da yapılır.
  - Yapılmamış bir iş ya da çalıştırılmamış bir test yapılmış gibi gösterilmez.
  - Teknik ayrıntılar ilgili aşamada çözülür.
- **Gerekçe (kullanıcı; sıra için 2026-12-04):**
  - Deneyler önce: atomiklik ve streaming erken doğrulansın.
  - Mock LLM önce: ücret ödemeden tekrar tekrar denenebilsin.
  - Bonuslar için: "yetişmeme durumu olmazsa".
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
  - Tablo yapısı ve 3.000 kişi: onaylanan tasarım; birkaç bin sahte alıcı isteği R-22'dendir.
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
    B-3 için planlanan farklı dillerde alıcı eklemesi daha sonra §26 kapsamında tamamlandı; ilk 3.000 kayıt
    korunarak 330 alıcı eklendi. Bütün veriyi ve referans tarihini yeniden üretmek için `make destroy && make up`.
- **Durum:** Uygulandı, doğrulandı (PLAN Aşama 4 kanıtı). Kitle pencerelerinin referans tarihine göre
  hesaplanması: uygulandı, doğrulandı (PLAN Aşama 5 kanıtı, §13).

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
  - Kullanıcıyla 2026-12-11'de netleştirilen diğer gerekçeler:
    - Koşulları eksiksiz uygulamak ve hatalı/boş kuralı reddetmek: eksik koşulla yanlış kişilere göndermemek.
    - Eşleşen kişi, ulaşılabilir kişi ve kanal sayılarını ayrı göstermek: kişi ve kanal sayılarını karıştırmamak.
    - Başlangıç dahil, bitiş hariç pencere kullanmak: tarih sınırlarını tüm kitle sorgularında tutarlı tutmak.
    - Test kapsamını davranışa göre ayırmak: aynı davranışı tekrar tekrar test etmemek.
- **Ek kararlar (Claude, Aşama 5):**
  - Kural biçimi `{"conditions": [...]}`. Koşul türleri:
    - `city`: `equals` alanıyla.
    - `activity`: `event` (`cart_add` / `purchase`), `happened` (true / false) ve `within_days` (1–365) alanlarıyla.

    Bir kuralda en fazla 10 koşul olabilir.
  - Doğrulama tek bir yerde (`App\Audience\SegmentRule::fromArray`), Laravel Validator ile yapılır. Hem HTTP
    isteği hem Claude'un çıktısı bu yoldan geçer.
  - 11 Aralık düzeltmesi: Kural hatalarında kullanıcıya “Gün sayısı”, “Şehir” gibi alan adları gösterilir.
    JSON hata anahtarları (`rule.conditions.1.within_days` gibi) değişmez; alan eşlemesi ve modele gönderilen
    otomatik düzeltme geri bildirimi aynı yolları kullanır. Doğrulama sınırları değişmedi.
  - Desteklenmeyen anahtarlar, kuralda ya da bir koşulda olsun, adıyla birlikte reddedilir. Yok sayılsalardı (örneğin
    `negate`) kuralın anlamı sessizce değişirdi.
  - Değerler katı doğrulanır: `within_days` gerçek bir tam sayı, `happened` gerçek bir boolean olmalıdır. `"7"`,
    `7.5` ya da `"yes"` dönüştürülmez, reddedilir.
  - Şehir, alıcıların yaşadığı şehirlerden biri olmalıdır; "Istanbul" gibi bir yazım hatası sessizce 0 kişi
    döndürmesin diye. Eşleşme birebirdir.
  - Olay koşulları `EXISTS` / `NOT EXISTS` alt sorgularıdır; aynı pencerede birden fazla olayı olan kişi bir kez
    sayılır. Bütün sayılar tek bir sorguda hesaplanır.
  - Bir kanal, izin varsa ve adreste en az bir boşluk olmayan karakter varsa ulaşılabilirdir. Bu tanım tek bir
    yerde, `AudienceCounter::SMS_REACHABLE` ve `EMAIL_REACHABLE` sabitlerinde durur; sayım, kitle ve gönderim aynı
    ifadeleri kullanır. 10 Aralık düzeltmesi (kullanıcı onayıyla): PostgreSQL'in `\S` kontrolü görünmez
    Unicode adresleri dolu sayıyordu. Artık `TextLength::blankCharacters()` ile Laravel'in boşluk/görünmez
    karakter kümesi parametre olarak `btrim` kontrolüne verilir; kayıtlı adresler değiştirilmez.
  - Endpoint: `POST /api/audience/count` (gövde `{"rule": …}`). Yanıt
    `{"data": {"matching", "reachable", "sms", "email", "reference_date"}}`; geçersiz kural 422 döner.
  - Aşama 4'teki geçici SQL yardımcısı kaldırıldı; testler artık gerçek kitle motorunu kullanıyor.
- **Güncel uygulama notu:**
  - Yalnızca "ve" desteklenir. "İstanbul ya da Ankara" gibi "veya" içeren bir brief bu biçimle ifade edilemez.
    Desteklenmeyen ya da belirsiz istek `needs_changes` ile durur; varsayımla koşul değiştirilmez (§14, §20).
  - Şehir eşleşmesi birebirdir; geçerli şehirlerin listesi segment çağrısında modele verilir.
  - Başlangıçtaki İngilizce kural doğrulama mesajları Aşama 13'te Türkçeleştirildi (§22).
- **Durum:** Uygulandı, doğrulandı (PLAN Aşama 5 kanıtı).

## 14. Desteklenmeyen istekler (T-21; Aşama 6, Ö-07'nin bir kısmı)

- **Karar (kullanıcı):** Desteklemediğimiz bir istek gelirse koşullar değiştirilip devam edilmez. Neyin
  desteklenmediği anlaşılır bir hatayla belirtilir; kullanıcı isteğini düzenleyip yeniden gönderir. Bunun için yeni bir
  soru-cevap akışı kurulmaz.
- **Gerekçe:** "Kullanıcı isteğini düzenleyebilsin."
- **Claude'un notu:** Kural tarafında desteklenmeyen bir koşul zaten reddediliyor (§13). Modelin desteklenmeyen
  isteği nasıl bildirdiği §15'te, Aşama 9'dan beri §20'de. Belirsiz brief kararı da §20'de.
- **Durum:** Uygulandı, doğrulandı (PLAN Aşama 6 kanıtı: desteklenmeyen istekte kural, kitle ve içerik üretilmiyor).
  Gerçek Claude ile de doğrulandı (2026-12-03, tek deneme): yaş isteği `needs_changes` aldı, içerik çağrısı yapılmadı
  (PLAN Aşama 9 kanıtı).

## 15. İçerik üretimi ve mock LLM (Aşama 6; Ö-02, Ö-04, Ö-05, Ö-06, Ö-24, Ö-26, Ö-27)

- **Karar (kullanıcı):**
  - **Mock (Ö-24):** Mock LLM, uygulamanın resmî SDK üzerinden gerçek API'ye bağlanır gibi bağlandığı sahte Claude
    servisidir ve normal Docker kurulumuna dahildir. Gerçek Claude'a geçişte bu servisin yerini gerçek API alır.
  - **Mock'un yanıtları (feedback sonrası, 2026-12-10):** Birebir beş örnek eşleşmesi yerine sınırlı
    anahtar kelime/kalıplar kullanılır; şehir, son N gün, sepet ve alışveriş koşulları brief'e göre değişir.
    Kullanıcı bu reviewer feedback maddesinin uygulanmasını onayladı. Tanınmayan koşul atlanmaz;
    önceki yalnız belirli örnekleri tanıma kararı bu değişiklikle geçersizdir. Genel bir doğal dil motoru kurulmaz.
  - **İki çağrı (Ö-02):** Segment ve içerik ayrı model çağrılarıyla üretilir. Önce segment kuralı alınır, backend'de
    doğrulanır, kitle hesaplanıp gösterilir; içerik üretimi ondan sonra başlar. Kural geçersizse ya da istek
    desteklenmiyorsa içerik çağrısı yapılmaz.
  - **Hatalı çıktı (Ö-04, feedback sonrası 2026-12-10):** Tamamlanmış ama doğrulanamayan model yanıtının hataları
    modele geri gönderilir; üretim başına en fazla iki otomatik düzeltme yapılır. Bu, kullanıcının onayladığı
    reviewer feedback'idir; kaynak case metnindeki açık bir "iki tur" maddesi olarak sunulmaz. Önceki
    "otomatik düzeltme yok" kararı bu değişiklikle geçersizdir.
  - **Değişkenler (Ö-06):** `{{first_name}}`, `{{last_name}}` ve `{{city}}`; bilinmeyen değişken reddedilir.
    Mesajda kullanılan bir değişkenin değeri bir alıcıda boşsa yedek metin uydurulmaz: eksik alan ve etkilenen kişi
    sayısı gösterilir, bu durum hata sayılmaz.
  - **Limitler ve karakter sayımı (Ö-05):** SMS en fazla 160, e-posta konusu en fazla 80 karakter; limitler değerler
    yerleştirildikten sonra kontrol edilir. Türkçe karakterler ve emojiler doğru sayılır. Ekran ve backend aynı
    örneklerde aynı sonucu verir; son kontrol backend'dedir.
  - **Yarım üretim ve eski yanıt:** Yarım ya da hatalı üretim başarılı görünmez. Yeni üretim başlatıldığında önceki
    üretimin yanıtı yenisini bozmaz.
  - **Sayfadan ayrılma (2026-12-03):** Üretim sürerken sayfadan ayrılınca (ör. başka bir kampanya açılınca) devam
    eden istek iptal edilir. Eski üretim yeni ekranı etkilemez; yarım kalan üretim kampanya olarak kaydedilmez.
  - **Dil (Ö-27):** İlk uygulamada arayüz ve içerik Türkçeydi. Güncel arayüz Türkçe kalır; her kampanyanın
    içeriği Türkçe ve İngilizce üretilir, alıcının dili onayda sabitlenir (§26).
  - **Vitest (Ö-26):** Frontend testleri için eklenir.
- **Gerekçe:**
  - Mock'un yeri: sonradan gerçek Claude API ile yer değiştirecek olması.
  - Mock'un yanıtları ve iki çağrı: kullanıcının ifadeleri ("mock her briefe aynı İstanbul kampanyasını
    döndürmesin", "hedef geçersiz veya desteklenmiyorsa içerik çağrısı atmayalım").
    Sonraki feedback, demo brief'inin şehir/gün/olumsuz etkinlik değişikliklerine de tepki vermesini istedi.
  - Limitler R-06'dan, değişkenler R-07'den ("`{{first_name}}` gibi"); desteklenmeyen istekte koşulların
    değiştirilmemesi §14'ten.
  - Otomatik düzeltme: reviewer, doğrulama hatalarının modele geri gönderilmesini istedi; kullanıcı bu feedback
    maddesinin uygulanmasını onayladı.
  - Sayfadan ayrılma: kullanıcı, başka bir kampanyaya geçince üretimin arkada sürüp yeni taslak kaydettiğini fark
    etti; ayrılma sırasında bu üretimin durdurulmasını istedi.
- **Ek kararlar (Claude, Aşama 6):**
  - `POST /api/generations` (gövde `{"brief": …}`, en fazla 2.000 karakter) tek bir NDJSON yanıtıdır; iki model
    ilk çağrısı bu yanıtın içinde sırayla yapılır. Düzeltme çağrıları da aynı yanıtta yer alır. Olaylar:
    - `audience`: doğrulanmış kural, kuralın okunur açıklaması ve kitle sayıları (§13'teki dört sayı ve demo tarihi).
    - `delta`: içerik metninden bir parça; `field` hangi alana ait olduğunu söyler (`sms.text`, `email.subject`,
      `email.body`). Güncel olay ayrıca `language` (`tr` / `en`) ve A/B üretiminde `variant` (`a` / `b`) taşır.
    - `repairing` (feedback sonrası): `stage`, `attempt`, `limit`; önceki geçersiz metinler bütün dil ve
      varyantlarda temizlenir. Son `done` veya `error`, toplam `repairs` sayısını da taşır.
    - `done`: doğrulanmış taslak ve kontrol sonuçları (değerler yerleşince en uzun hal, eksik değerler).
    - `error`, `code` ile: `unsupported` (desteklenmeyen istekler ve nedenleri; Aşama 9'da `needs_changes` oldu,
      §20), `invalid_output` (şemaya uymayan
      yanıt, geçersiz kural, tanımsız değişken ya da limit aşımı; sorunların listesiyle), `incomplete` (yanıt yarıda
      kaldı), `unavailable` (modele ulaşılamadı).

    Yalnızca `done` başarıdır (§5).
  - **Düzeltme uygulaması (2026-12-10):** İki hak kitle ve içerik arasında ortaktır; ayrı ayrı iki hak
    verilmez. Her tur yeniden aynı şema ve backend kontrollerinden geçer. Yalnızca son geçerli yanıt tek kampanya
    olarak kaydedilir. Desteklenmeyen/belirsiz istek veya bu sorunları açıkça bildiren tutarsız JSON düzeltilerek
    sessizce kullanılmaz. Ret, token sınırı, kopan akış ve bağlantı hatası bu döngüye girmez. Mevcut bağlantı
    iptali ve proxy gecikmesi sınırları aşağıdaki gibi kalır.
    - Son geçersiz yanıt ve en fazla sekiz doğrulama hatası, talimat olmayan JSON verisi olarak gönderilir.
      Geri bildirim en fazla 16 KiB'dir; büyük yanıt kesilir ve `truncated` belirtilir. Alıcı listesi ve gerçek
      kişiselleştirme değerleri modele eklenmez. Önceki denemelerin tamamı biriktirilmez.
    - Her düzeltme ayrı çağrı olarak kullanım günlüğüne ve canlı değerlendirme bütçesine girer (§20).
      Bu sınırlar, düzeltmenin kontrolsüz çağrı/geçmiş büyümesine dönüşmesini önleyen uygulama kararlarıdır.
    - Doğrulama (2026-12-10): yeni beş akış testi önce eski kodda başarısız oldu; değişiklikten sonra
      izole PostgreSQL üzerinde 308 PHPUnit testi / 5.861 assertion geçti. Vitest 72 test, Pint, ESLint,
      Prettier, Larastan ve vue-tsc temiz. İzole Compose yığınında Playwright 28 geçti / 1 ücretli test atlandı.
      Düzeltme sırasında metinlerin silinmesi ve son A/B + TR/EN taslağı ekran görüntüleriyle kontrol edildi.
      Bu ilk kontroller anahtarsız ve ücretsizdir. 2026-12-11'de kontrollü bozuk kural JSON'u ve eksik
      B/EN gövde, gerçek Claude'a doğrulama hatalarıyla geri gönderildi. Ortak iki düzeltme hakkıyla geçerli
      taslak oluştu; model ve backend kontrolleri geçti. Başlangıçtaki iki hata fixture'dır, gerçek modelin
      kendiliğinden yaptığı hatalar olarak sunulmaz (PLAN: güvenlik payı ve canlı doğrulama).
    - Bütçe provası da mock ile geçti: iki düzeltme dahil dört çağrı kaydedildi, dört çağrı için en kötü durum
      rezervi ayrıldı. `real-claude.spec.ts` bu provada **fake modda** çalıştı; düzeltilen A/B + TR/EN kampanyası
      düzenlenip mock provider'a gönderildi. Kayıtta `repairs=2`, bütçede dört çağrı görüldü. Hazır mock
      %30 yazdığı, L01 beklentisi %17/SEPET17 olduğu için model sonucu beklenen FAIL, backend ve teslim PASS
      olarak ayrı raporlandı. Gerçek harcama sıfırdır; rezerv ve hesaplanan kullanım yalnız prova değeridir.
  - Segment çağrısı akışsız, içerik çağrısı akışlıdır.
  - Aşama 6'daki ilk JSON biçimleri:
    - Segment: `{"status": "ok", "rule": {…}}` (kural biçimi §13) ya da
      `{"status": "unsupported", "unsupported": [{"request": …, "reason": …}]}`. Aşama 9'da dört alanlı tek biçime
      geçti (§20).
    - İçerik: `{"sms": {"text": …}, "email": {"subject": …, "body": …}}`.
    - Güncel biçim: segmentte `status`, `rule`, `unsupported`, `unclear` birlikte bulunur; durum `ok` veya
      `needs_changes` olur (§20). İçerik iki dili taşır: Türkçe `sms` / `email` üst düzeyde, aynı biçimdeki
      İngilizce içerik `en` altında yer alır (§26). A/B yanıtı bu iki dilli içeriği ayrı `a` ve `b` alanlarında
      taşır (§25). İlk tek dilli JSON artık güncel şemayı karşılamaz.

    Eksik ya da fazladan alan, yanlış tip ve boş metin reddedilir. İlk biçimde `unsupported` yanıtıyla gelen kural
    kullanılmıyordu; güncel biçimde `needs_changes` için `rule` null olmalıdır. Desteklenmeyen veya belirsiz
    koşul bildiren yanıtın kuralı hiçbir durumda kullanılmaz.
  - İçerik akarken model JSON'u henüz tamamlanmamıştır. Backend onu toleranslı bir okuyucuyla izler ve her
    dil/varyanttaki üç metin alanının çözülmüş halini `delta` olarak gönderir (normalde 6, A/B'de 12 alan);
    bir kaçış dizisi (`\"`, `ş`) ya da bir emojinin iki yarısı ayrı parçalara düşse de ekrana bozuk karakter gitmez.
    Yanıt bitince JSON katı biçimde ayrıştırılır;
    geçerli taslak yalnızca `done` ile gelendir.
  - Karakter sayımı: metin Unicode NFC biçimine getirilir ve görünen karakter (grapheme) sayılır; backend'de PHP
    `intl` (`grapheme_strlen`), ekranda `Intl.Segmenter`. İkisi aynı örnek dosyasıyla
    (`tests/Fixtures/text-length.json`) test edilir.
  - Değişken sözdizimi `{{ad}}`; parantez içindeki boşluk serbest. Listede olmayan bir ad, kapanmamış `{{` ya da
    eşi olmayan `}}` reddedilir.
  - Limitler, ilgili kanaldan ulaşılabilen her alıcının değerleri yerleştirilerek ölçülür (SMS için SMS'le, konu
    için e-postayla ulaşılabilenler). En uzun hal ve limiti aşan alıcı sayısı bildirilir. Kanalda ulaşılabilen alıcı
    yoksa değişkenler boş kabul edilerek ölçülür. Eksik değerler de aynı kanal kitlesinde sayılır.
  - Başlangıçtaki birebir örnek eşleştirmesi, 10 Aralık feedback'inden sonra aşağıda açıklanan sınırlı
    brief yorumuyla değiştirildi. Örnekler ve hata durumlarını elle denemek için işaretler README'dedir.
  - Aşama 6'nın ilk uygulaması yalnız sahte servise bağlanıyordu. Aşama 9'dan beri üretimin gerçek ya da sahte
    olması `ANTHROPIC_MODE` ile seçilir (§20). PHPUnit testlerinde sahte servisin adresi çözülemeyen bir adrestir;
    sahte transport kurmayı unutan test gerçek modele ulaşmak yerine hata verir.
  - Yeni üretim başlayınca önceki istek iptal edilir ve ekran yalnızca son üretimin olaylarını işler. Aşama 3'teki
    composable'da eski üretimin iptal hatası yeni üretimin durumunu ezebiliyordu; bu düzeltildi.
  - Üretimi başlatan ekran kapanınca (`useNdjsonStream`, bileşenin kapsamı kapanınca) istek iptal edilir ve geç
    gelen hiçbir olay işlenmez. Sunucu kapanan bağlantıyı bir sonraki yazmasında fark edip durur; Claude bağlantısı
    da kapanır (§20, İptal). Kayıt yalnızca `done`'dan hemen önce yapıldığından durdurulan üretim kaydedilmez.
    (2026-12-03; o güne kadar ekran kapanınca istek sürüyordu.)
- **Claude'un notu:**
  - Başlangıçta GSM-7 / UCS-2 segment hesabı yoktu (U-02). 10 Aralık feedback'iyle bilgi amaçlı
    parça sayacı eklendi; güncel davranış aşağıdaki SMS başlığındadır.
  - Kural doğrulamasının ayrıntı mesajları başlangıçta Laravel'in İngilizce varsayılanlarıydı;
    Aşama 13'te Türkçeleştirildi (§22, Ö-28).
  - Vitest için somut ihtiyaç: eski üretimin geç gelen yanıtını ve `done` gelmeden biten akışı tarayıcı olmadan test
    etmek.
  - Sunucu, tarayıcının gittiğini ancak bir yazma başarısız olunca anlar; kapanan bağlantıya ilk yazma genellikle
    başarılı görünür. Tarayıcı uygulamayla aynı `localhost`'taysa (izole e2e) bu hemen olur. Ana makinedeki
    tarayıcıyla Docker'ın port vekili arasında yaklaşık 1 sn sürdü (PLAN Aşama 9 kanıtı, 2026-12-03). Bu yüzden:
    - kitle hazırlanırken ayrılınca içerik çağrısı yine başlar ve ilk bir iki parçasında kesilir; gerçek modda bu
      kısa, ücretli bir çağrıdır;
    - yanıtın son saniyesi içinde ayrılınırsa üretim bitip kaydedilebilir. Bu denenmedi; ölçülen gecikmeden
      çıkarılan bir sonuçtur.

    Kesin bir durdurma için ekran ayrılırken sunucuya ayrıca "iptal" bildirebilirdi (üretime kimlik, bir iptal
    endpoint'i, her adımda kontrol). Önerildi; kullanıcı istemedi, bu sınırlarla devam edildi (2026-12-03).
- **Durum:** Mock LLM ile uygulandı, doğrulandı (PLAN Aşama 6 kanıtı). Gerçek Claude ile aynı akış doğrulandı
  (2026-12-03, tek deneme: örnek brief'ten kayıtlı kampanya 8,1 sn'de; PLAN Aşama 9 kanıtı). Sonradan eklenen A/B
  (§25) ve iki dil (§26) istemleri 2026-12-05'teki canlı değerlendirmede gerçek Claude ile denendi (§20).

### Mock'un güncel uygulama sınırı — 10 Aralık 2026

Şehir listesi kitle çağrısında backend'in sistem promptundan, içerik çağrısında doğrulanmış kitle özetinden
okunur. Her istek kendi brief'ini yorumlar; önceki çağrıdan kural/teklif tutulmaz. Küçük kalıp sözlüğünün
tüketemediği metin `needs_changes` üretir. Böylece esnek şehir/gün seçimi, bilinmeyen bir filtreyi sessizce
atmaya dönüşmez. Kitle sayımı ve son doğrulama yine backend'dedir.

Mock tek şehir, birlikte sağlanan etkinlikler ve ortak 1–365 günlük pencere destekler. Açık yüzde indirim,
promosyon kodu, ücretsiz kargo, teşekkür veya sepet hatırlatmasından TR/EN ve A/B şablonları üretir.
Kod korunur; belirtilmeyen teklif, tarih veya teslimat vaadi uydurulmaz. Sözlük dışında kalan yazım/koşul
reddedilir; bu gerçek Claude'un dil yeteneği veya güvenlik garantisi değildir. Mevcut repair, kopma,
max_tokens ve gecikme işaretleri aynı HTTP/stream yolunda kalır. Yeni bağımlılık, migration veya gerçek
model prompt değişikliği yoktur. Doğrulama kaydı PLAN'ın 10 Aralık mock başlığındadır.

11 Aralık'ta aynı hatırlatma niyetini taşıyan tam “hatırlat” kelimesi de sözlüğe eklendi. Kelime sınırı
korunur: “hatırlatmadan” kabul edilmez; brief'e eklenen desteklenmeyen koşullar yine reddedilir.
Gerekçe, desteklenen bir isteğin bu yaygın ifadesinin gereksiz yere reddedilmesini önlemektir.
Kapsam genel Türkçe çözümleme değildir. Testler PLAN'ın “Kural hata mesajları ve mock hatırlat ifadesi” kaydında.

### SMS kodlaması ve parça tahmini — 10 Aralık 2026

Kullanıcının onayladığı feedback doğrultusunda görünen karakter sayacının yanına kodlama ve parça tahmini
eklendi. Case'in 160 SMS / 80 konu sınırı aynı görünen-karakter tanımıyla korunur; birkaç SMS parçası olması
tek başına geçersizlik nedeni değildir. Yeni provider çağrıları, mesaj satırları veya kuyruk işleri oluşturulmaz.

Standart demo hesabı GSM-7 için tek parçada 160, çok parçada 153 septet; Unicode için 70/67 UTF-16 birimidir.
GSM uzatma karakterleri iki septet, BMP dışı emoji iki UTF-16 birimi tutar. İki birimlik kaçış/surrogate
çifti parçalar arasında bölünmez. Ulusal dil tabloları, smart encoding ve operatöre özel kapasite farkları
uygulanmaz; bu nedenle sonuç tahmindir. [Kapasiteler](https://www.twilio.com/docs/glossary/what-sms-character-limit),
[GSM alfabesi](https://www.twilio.com/docs/glossary/what-is-gsm-7-character-encoding),
[Unicode birimleri](https://github.com/TwilioDevEd/message-segment-calculator/blob/main/src/libs/EncodedChar.ts).

- `SmsSegments` ve `smsSegments.ts` aynı 26 sınır örneğiyle test edilir. Hesap metni değiştirmez.
  Şablon, uygulamanın kaydettiği NFC biçiminde; kişiselleştirilmiş mesaj ise gönderilecek haliyle ölçülür.
  Alıcı adındaki ayrık Unicode karakterler sessizce normalleştirilmez.
- Üretim ve düzenleme ekranları **şablon tahmini** der. Önizleme, backend'in seçili kişinin dili ve açık
  varyantı için hesapladığı `rendered.sms.transport` / `rendered_b.sms.transport` sonucunu gösterir.
- Her dil/varyantın `checks.sms_segments` alanı, o dilde SMS ile ulaşılabilen kişilerde en yüksek parça
  sayısını (`max`) ve çok parçalı mesaj alacak kişi sayısını (`multipart`) içerir. Alıcı yoksa ikisi de sıfırdır.
  A/B'de bu, bölünmeden önce bütün ilgili dil kitlesinin tahminidir; ekranda böyle etiketlenir.
- Geçerli sayım, yeni önizleme beklenirken veya önizleme hatasında eski metnin sonucu olarak gösterilmez.

Durum: uygulandı, izole testlerde doğrulandı. Kullanıcının ayrı onayıyla yerel uygulamaya geçiş de
11 Aralık 2026'da tamamlandı; build ve sunulan dosyalar HTTP üzerinden karşılaştırıldı. Komutlar, test
sınırları ve yerel geçiş kanıtı PLAN'ın SMS kaydında. Migration ve yeni bağımlılık yoktur.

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
  birbirinin değişikliğini ezmesin", "başka site kayıt onay işlemi başlatamasın").
  Kitle için kullanıcının gerekçesi: yalnızca kişi sayısını karşılaştırmak yetmez, sayı aynı kalırken kişiler
  değişmiş olabilir. Onaylanan kitlenin saklanması gönderimin ona bağlanması içindir. İnsan onayı R-08'den gelir
  ("Claude önerir, son kararı insan verir").
- **Ek kararlar (Claude, Aşama 7).** Kullanıcıya uygulamadan önce kısaca anlatıldı.
  - **Veri.**
    - `campaigns`: brief, doğrulanmış kitle kuralı, durum (`draft` / `approved`), son revizyonun numarası,
      onaylanan revizyon ve onay zamanı. İlk sürümde kural değişmiyordu; 2026-12-10 geri bildirimiyle taslakta
      düzenlenebilir oldu ve revizyonun parçası haline geldi (aşağıdaki ek karar).
    - `campaign_revisions`: her kayıt yeni bir revizyondur (kural, SMS, konu, gövde; kaynak: `generated` ya da `edited`).
      Revizyonlar değişmez; `(campaign_id, number)` benzersizdir.
    - `campaign_audiences`: ekranda gösterilen her kitle hali, kişi kişi (aşağıda "Kitle sürümü"). Değişmez;
      `(campaign_id, version)` benzersizdir. `campaigns.approved_audience_id` onaylanan hali gösterir.
  - **Kayıt anı.** Üretim `done` ile bitince sunucu taslağı yeni bir kampanyanın 1. revizyonu olarak kaydeder;
    `done` olayı kampanya numarasını taşır ve ekran `/campaigns/{id}` adresine geçer. Hatayla ya da yarıda biten
    üretim hiçbir şey kaydetmez. Art arda iki üretimde ilki iptal edildiği için kaydedilmez; tamamlanan her üretim
    ayrı bir kampanyadır (ON-8).
  - **Endpoint'ler:**
    - `GET /api/campaigns`: son 20 kampanya.
    - `GET /api/campaigns/{id}[?audience_since=v]`: son revizyon, kitle, sürümü ve sayıları (taslakta her açılışta
      güncel veriyle; onaylı kampanyada saklanan onaylı kitle, §17), son revizyonun kontrolleri, onaylanabilirlik, önizleme için kitleden 10 kişi (ulaşılabilirler önce)
      ve onaylıysa onaylanan kitlenin sayıları. `audience_since` ekranın incelediği sürümdür; kitle o sürümden
      farklıysa `audience.changes` neyin değiştiğini verir.
    - `POST /api/campaigns/{id}/revisions` `{base_revision, rule, sms, email, en, b?}`: kural ve metinleri
      `base_revision + 1` olarak birlikte kaydeder (201). İkisi de değişmediyse revizyon oluşturmaz (200).
    - `POST /api/campaigns/{id}/preview` `{base_revision, rule, recipient_id, sms, email, en, b?}`: ekrandaki
      kaydedilmemiş kuralın kitlesini hesaplar ve metinleri o kişilere karşı kontrol eder. Seçilen kişi bu kitlede
      olmalıdır. Aday kural için revizyon veya kitle kaydı yazmaz. Yanıt `base_revision`, `audience` (kural,
      özet, sayılar, diller, sürüm), `samples`, `split`, kontroller ve kişiselleştirilmiş metni taşır. Eski API
      istemcileri kuralı göndermeyebilir; bu durumda kayıtlı kural kullanılır. Gönderilmiş geçersiz kural atlanmaz.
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
    - **Boş metin ve boş değer (teslim provası, 2026-12-05).** Codex'in bağımsız incelemesi (kullanıcı yaptırdı,
      kaynak `fec3430`) bir hata buldu: modelden yalnızca Unicode boşlukları (ör. U+00A0, U+2003, U+2028) gelince
      taslak kaydediliyor ve onaylanabiliyordu. Aynı metin düzenlemede 422 alıyordu. Hata bizim kodumuzda da
      testle gösterildi.
      - Karar (kullanıcı): Üretimde ve düzenlemede aynı doğrulama çalışır. Kişiselleştirme değerleri de aynı tanımla
        kontrol edilir, ama mevcut davranış korunur: eksik alan gösterilir, otomatik yedek metin eklenmez, girişe
        engel konmaz.
      - Tanım (Claude önerdi; kullanıcı "saydığın düzeltmeleri yap" diyerek onayladı): Unicode boşluklar ve görünmez
        karakterler kırpılınca hiçbir şey kalmıyorsa metin boştur (`TextLength::isBlank`, Laravel'in `Str::trim`'i).
        Düzeltmeden önce kaydedilmiş böyle bir revizyon onayda yeniden kontrol edilir ve reddedilir.
      - Claude'un notu: Her isteği kırpan `TrimStrings` de `Str::trim` kullanır. Bu yüzden model yanıtı, düzenleme
        ve alıcının değeri aynı durumlarda boş sayılır. PHP'nin `trim()`'i yalnızca ASCII boşlukları tanıdığı için
        hata oluşmuştu.
  - **Onay şartları.** Hepsi aynı transaction'da, kampanya satırı kilitliyken kontrol edilir:
    - kampanya taslak durumunda;
    - istenen revizyon son kaydedilen revizyon;
    - kitle, istenen sürümle birebir aynı;
    - o revizyon bugünkü verilerle kontrolden geçiyor;
    - kitlede SMS ya da e-postayla ulaşılabilen en az bir kişi var.

    Kitle bir kez okunur; sürüm karşılaştırması, metin kontrolü ve saklanan kişiler aynı okumadan gelir. Onay
    geçerse o kitle hali kampanyaya bağlanır.
  - **Kitle sürümü.** Kural revizyona, o kurala uyan kişiler ve bilgileri kitle sürümüne bağlıdır.
    Kural farklı olsa da aynı kişiler eşleşebilir; bu yüzden onayda hem revizyon hem kitle sürümü karşılaştırılır. Sürüm, kitledeki herkes için şu alanların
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
    - Kaydedilmemiş kural veya metinle uygulama içinde başka sayfaya geçerken özel pencere açılır. Sekme
      kapatma/yenileme için tarayıcının `beforeunload` uyarısı kalır; bu uyarının görünümü uygulamadan değiştirilemez.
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
  - Kitle sürümüne yalnızca kanalı, adresi ya da mesaj metnini değiştiren alanlar girer. Mesajı etkileyen yeni bir
    alan eklenirse sürüme de eklenmeli. Aşama 17'den beri kişinin alacağı dil de sürümdedir (§26).
  - Gösterilen her kitle hali saklandığı için kampanya okuma isteği de yazma yapabilir. Kayıt yalnızca yeni bir
    hal görüldüğünde olur. Veri sık değişirse tablo büyür; temizlik eklenmedi.
  - Saklanan onaylı kitle onay anındaki halidir. Gönderim anındaki izin kontrolü §17'de.
  - `Origin` ya da `Sec-Fetch-Site` göndermeyen istemciler (curl, testler) kabul edilir. Bunlar tarayıcı değildir;
    bir ziyaretçinin tarayıcısı üzerinden istek taşıyamazlar.
  - İstemci bağlantıyı `done`'dan hemen önce keserse, sunucuda kimsenin görmediği bir taslak kampanya kalabilir.
    Yalnızca taslaktır, onaylanmamıştır ve listede görünür.
  - Bulunan hata: adresi olmayan bir kişide ulaşılabilirlik ifadesi `false` yerine `NULL` veriyordu ve azalan
    sıralamada `NULL` başa geçiyordu. Önizleme listesinde ulaşılamayan kişi ilk sıraya çıkıyordu; düzeltildi.
    Sayımlar etkilenmiyordu (`filter` içinde `NULL` sayılmaz).
- **Durum:** Uygulandı, doğrulandı (PLAN Aşama 7 kanıtı). Onayın gönderimi başlatması Aşama 8'de eklendi (§17).

### 10 Aralık 2026 geri bildirimi: kural editörü ve onay pencereleri

- **İstek ve onay:** Kullanıcı, değerlendirme geri bildirimindeki kural düzenleme, kişi/kanal özetiyle ayrı onay
  penceresi ve uygulama içi iptal/ayrılma pencerelerini bu adımda uygulamamızı istedi. Bu ek davranışlar geri
  bildirimden gelir; orijinal case'in birebir cümleleri olarak sunulmaz.
- **Uygulama kararı:** Mevcut AND koşulları şehir, olay, oldu/olmadı ve gün sayısı üzerinden düzenlenir;
  yeni OR veya olay sırası desteği eklenmez. Kural ve bütün A/B + TR/EN metinleri aynı değişmez revizyona yazılır.
  Böylece yalnız kural değiştiğinde, kişi sayısı ve kitle sürümü aynı kalsa bile eski revizyon onaylanamaz.
- **Veri geçişi:** `campaign_revisions.rule` eklenir ve eski revizyonlar, o dönemde değişmeyen kampanya
  kuralından doldurulur. `campaigns.rule` son revizyonun uyumluluk kopyasıdır; okuma revizyondan yapılır.
  Onaylı kitleler, mesajlar ve kuyruk işleri değişmez. Kayıtlı kural yapısal olarak yeniden doğrulanır; o şehirde
  bugün kimse kalmaması eski kampanyanın açılmasını engellemez. Yeni girdide mevcut şehir doğrulaması devam eder.
- **Önizleme:** Yeni kuralın kitle ve kişiselleştirme kontrolleri backend'de yapılır. Geçersiz/boş kural eski kitleyi
  göstermeye devam etmez. Geç gelen önizleme cevabı yeni kuralın sonucunu ezmez. İçerik kendiliğinden yeniden
  üretilmez; pazarlamacı metni yeniden inceler. Kaydetmek kitleyi kendiliğinden incelenmiş saymaz.
- **Onay penceresi:** İlk tıklama hiçbir gönderim isteği yapmaz. Pencere revizyonu, kuralı, referans tarihini,
  ulaşılabilir farklı kişi sayısını, SMS/e-posta sayılarını, dilleri, varsa A/B bölmesini ve planlanan zamanı
  gösterir. Bu özet açıldığı anda sabitlenir; arka planda değişen revizyon/kitle onun yerine geçmez. Kullanıcı
  ikinci kez onaylayınca aynı bağlam sunucuya gider. Sunucu kampanya kilidi altında yeniden doğrular; pencere
  açıkken değişen kitle veya revizyon sessizce onaylanmaz. Vazgeçmek ve Escape hiçbir iş oluşturmaz.
- **Diğer pencereler:** Plan iptali ve kaydedilmemiş kural/metinle SPA'dan ayrılma, ortak `ConfirmDialog`
  bileşenini kullanır. `<dialog>` odağı pencerenin içinde tutar; başlangıç odağı vazgeçme düğmesidir, kapanınca
  önceki odağa dönülür. Sekme kapatma/yenileme tarayıcının yerleşik uyarısında kalır.
- **Kanıt ve sınır:** Test komutları ve sonuçları `docs/PLAN.md` geri bildirim kaydında, kabul senaryoları
  `docs/ACCEPTANCE.md` FB-1–FB-5'te. Bu değişiklik için ücretli Claude çağrısı yapılmadı.

**11 Aralık birleşik doğrulama düzeltmesi:** Onay bölümündeki A/B kişi sayıları da ana kitle kartı gibi
aday kuralın doğrulanmış önizlemesinden okunur. Önizleme beklenirken veya kural geçersizken eski
dağılım gösterilmez. Önceki ekran kaydedilmiş kampanyanın sayısını kullanıyordu; gönderim zaten
engellense de kullanıcıya yanlış sayı gösteriyordu. `rule-edit.spec.ts` bu farkı eski kodda yakaladı.

## 17. Gönderim, mock provider ve canlı takip (Aşama 8; Ö-10, Ö-11, Ö-14, Ö-15)

- **Karar (kullanıcı):**
  - Onaylanan mesajlar mock SMS / e-posta servisine gider; sonuçlar ekrandan takip edilir.
  - Onay, mesaj kayıtları ve kuyruk işleri birlikte kaydedilir; bir hata olursa hepsi geri alınır.
  - Onaylanan metin ve kitle korunur. Onaylı kampanyanın önizlemesi saklanan bilgileri kullanır.
  - Her gönderimde izin kontrol edilir (Ö-14). İzin kaldırılmışsa ya da adres değişmişse o kanal atlanır. Yeni
    alıcı eklenmez.
  - Eski deneme kampanyaları otomatik gönderilmez.
  - Mock servis kabul ettiği mesajları kalıcı saklar; aynı iş tekrar çalışsa ya da sistem yeniden başlasa da aynı
    mesajı iki kez kabul etmez (Ö-11).
  - Takip ekranı yenilenince kaldığı yerden devam eder. Geç gelen eski yanıtlar ekrandaki yeni durumu değiştirmez.
  - Tarayıcıdan metin değiştirilip onaylanınca doğru metnin ulaştığı gösterilir (referans veri setinde 2 SMS,
    2 e-posta).
  - İkinci tur (2026-12-02):
    - Onay verilmiş ama cevabı ekrana ulaşmamışsa ekran kampanyayı yeniden sorar.
    - Ekranda kabul edilen metin gönderimde patlamaz. Denenen uç durum: 40 aile emojili konu ve 12.000 "ğ"li gövde.
    - Testler geliştirme verisine dokunmaz.
  - Üçüncü tur (2026-12-02): Onay cevabında iki durum daha ele alınır: 200 gelir ama JSON yarım kalır; kontrol
    sorgusu döner ama ilk onay isteği sunucuda hâlâ sürer. Sonuç belirsizken ekran kesin başarı ya da kesin
    başarısızlık göstermez.
- **Gerekçe:** Kullanıcı bunları istenen davranış olarak verdi. Mock servisin kalıcı saklamasının gerekçesi
  kullanıcının sözüyle: aynı iş tekrar çalışsa ya da sistem yeniden başlasa da aynı mesaj iki kez kabul edilmemiş
  olsun. İzin şartı R-04'ten, çift gönderim yasağı R-11 ve T-15'ten gelir.
- **Ek kararlar (Claude, Aşama 8).** Plan uygulamadan önce kullanıcıya sunuldu.
  - **Gönderim birimi (Ö-10).** Mesaj başına bir `messages` satırı ve bir `SendMessage` kuyruk işi. Satır onayda
    yazılır: kişi, kanal, adres, alıcı adı ve onaylanan revizyonun o kişinin onaylanan değerleriyle doldurulmuş
    metni. Doldurma önizlemedeki `MessageTemplate::render` ile yapılır. `(campaign_id, recipient_id, channel)`
    benzersizdir. Her mesajın kendi `idempotency_key`'i (UUID) vardır ve her çağrıda gider.
  - **Atomik onay.** Satırlar ve işler onay transaction'ında yazılır. İşler database kuyruğuna aynı bağlantıdan
    gider (§3). Transaction dışından çağrılırsa `DeliveryScheduler` hata verir.
  - **Durumlar.** `queued`, `sending`, `retrying`; sonuçlananlar `sent`, `failed`, `skipped`, `unknown`. Her
    güncelleme "henüz sonuçlanmadıysa" koşuluyla yapılır. Bu yüzden geç kalan ya da tekrar çalışan bir iş,
    sonuçlanmış mesajı değiştiremez.
  - **Her denemede kontrol (Ö-14).** Kişinin güncel verisi hız sınırı ya da 429 beklemesinden sonra okunur
    (`AudienceCounter::SMS_REACHABLE` / `EMAIL_REACHABLE`). 10 Aralık düzeltmesiyle izin/adres kontrolü ve
    gönderime alma aynı kısa transaction içindedir; ayrıntı aşağıdaki geri bildirim kaydında.
    Atlama nedenleri şunlardır: `consent_withdrawn`,
    `address_missing`, `address_changed` (onaylanan adresten farklı) ve `recipient_deleted`. Atlanan mesaj
    "başarısız" sayılmaz (GN-13).
  - **Mock provider (Ö-15).** `docker/mock-provider`: Node 24 ve yerleşik `node:sqlite`, bağımlılık yok.
    - Kanal başına endpoint: `POST /v1/sms`, `POST /v1/email`, `Idempotency-Key` başlığıyla.
    - Anahtarla durum sorgusu: `GET /v1/{kanal}/{anahtar}`.
    - Gövde en çok 1 MiB olabilir; bayt sayılır ve parçalar birleştikten sonra çözülür. Uygulama metin başına
      20.000 karaktere izin verir; JSON'da kaçışlı yazılınca bu alan başına en çok 240 KB eder.
    - Kabul edilen mesaj, yanıttan önce diske yazılır (WAL, `synchronous=FULL`) ve `provider-data` volume'ünde
      durur. Aynı anahtar yine gelirse ilk kabul döner (`duplicate: true`), rastgele ret ya da gecikme uygulanmaz;
      farklı içerikle gelirse 422.
    - Hata modları ortam değişkenleriyle ya da `PUT /_control` ile açılır: 429 (`Retry-After`), 503, yavaş yanıt,
      kabul edip yanıtı kaybetme ve 422 ret.
    - **Demoda varsayılan olarak açık (kullanıcı, 2026-12-06).** Kullanıcının isteği: demo açılınca retry davranışı
      ve 429 görünsün; hata, gecikme ve 429 için seçilen varsayılanlar akışı gereksiz uzatmasın. Şartname de mock
      provider'ın arada hata, gecikme ve 429 dönmesini ister.
      - Değerler (Claude seçti): geliştirme yığınında (`compose.yaml`) çağrıların %5'i 503,
        %2'si 429 (`Retry-After` 1 sn), %1'i yavaş yanıt (5 sn). Yanıt kaybı ve kalıcı ret kapalı.
      - `compose.e2e.yaml` hepsini 0 yapar: e2e testleri ve CI provider çağrılarını sayar. Yük deneyi kendi
        oranlarını verir.
      - Deneme (izole yığın, demo verisinin tamamı, örnek kampanya, 417 mesaj): hatasız 3 sn, demo ayarlarıyla 13
        sn. İkisinde de 417 mesajın hepsi `sent`; başarısız ya da sonucu bilinmeyen yok, provider'da 417 ayrı anahtar.
        Demo ayarlarıyla 24 kez 503, 8 kez 429 ve 3 yanıtsız çağrı oldu; 33 mesaj yeniden denendi (PLAN Aşama 19).
      - **Claude'un notu:** 429 bütün kanalı `Retry-After` kadar durdurur (§19); kitle büyüdükçe süre de uzar. Compose
        `.env`'i e2e yığınında da okur: oranlar `.env`'e yazılırsa e2e testleri de onlarla çalışır. Bu yüzden README
        kabuk ortam değişkenini ya da `PUT /_control`'ü önerir.
    - Kendi sınırı vardır: bir kanalda 1 saniyede 100'den fazla çağrı gelirse fazlasına 429 döner.
    - Her çağrı zaman damgasıyla kaydedilir. `/v1/messages` gelenleri listeler; `/_stats` kanal başına herhangi bir
      1 saniyelik pencerede gelen en çok çağrıyı verir.
  - **Mesajdaki metinler.** Konu, alıcı adı ve provider'ın mesaj kimliği `text` sütunlarda tutulur; kısaltılmaz.
  - **Cevabı belirsiz onay.** Onay isteği cevapsız kalır (bağlantı kopar), 5xx döner ya da 2xx cevabın gövdesi
    eksik gelirse (JSON yarım ya da `data` yok; `lib/api.ts` bunu başarı saymaz, `unreadable_answer`) sonuç
    bilinmiyor sayılır. Ekran bunu mavi bir bilgi notuyla söyler ve kampanyayı 1,5 sn arayla en çok 6 kez yeniden
    okur; bu sırada onay düğmesi kapalıdır.
    - Kampanya bu revizyonla onaylanmışsa onay başarılı sayılır ve takip ekranı açılır.
    - Başka bir revizyonla onaylanmışsa ya da daha yeni bir revizyon kaydedilmişse onay verilmemiştir; neden
      söylenir.
    - Hâlâ taslaksa ve son revizyon aynıysa sonuç bilinmiyor olarak kalır: ilk istek sunucuda sürüyor olabilir.
      Ekran "Onayın sonucu henüz belli değil" der, onay düğmesini yeniden açar ve kampanyanın iki kez
      onaylanmayacağını söyler. Sonradan gelen bir okuma ya da yeniden onaylamanın 409'u kampanyayı bu revizyonla
      onaylı gösterirse başarı olarak ele alınır.
    - **Kullanıcı düzeltmesi (2026-12-03).** Onaya basıp cevap gelmeden Sistem durumu'na geçen kullanıcıyı, geç
      gelen cevap eski kampanyanın takip ekranına geri götürüyordu. İstek: başka sayfaya geçtiyse orada kalsın,
      onaylanan gönderim devam etsin. Kampanya ekranı artık takip ekranına yalnızca kendisi hâlâ açıksa geçer;
      kapanınca onayın sonucunu sormayı da bırakır. Onay isteği iptal edilmez, gönderim ekrandan bağımsız sürer.
      Uçtan uca test eski kodda kırmızıydı (PLAN Aşama 8, sonradan düzeltme).
  - **Eski kampanyalar.** Gönderim eklenmeden önce onaylanmış kampanyalar için geriye dönük mesaj oluşturulmaz.
    Takip ekranı bunlarda "gönderilmedi" gösterir.
  - **Onaylı kampanyanın ekranı.** Onaydan sonra kampanya okuma ve önizleme, canlı veri yerine saklanan onaylı
    kitleyi kullanır. Kitle değişikliği farkı yalnızca taslakta gösterilir.
  - **Takip.**
    - `GET /api/campaigns/{id}/delivery` şunları verir: durum (`draft`, `not_sent`, `sending`, `done`), kanal ve
      durum bazında sayılar, deneme ve yeniden denenen sayısı ve en çok 50 mesaj (sorunlular önce). Her istekte
      mesajlardan hesaplanır; bu yüzden sayfa yenilenince kaldığı yerden sürer.
    - `/campaigns/{id}/delivery` ekranı `scheduled` ve `sending` durumlarında 1,5 sn'de bir sorar;
      sonuçlandığında durur. Başarılı onay ekranı buraya götürür.
  - **Geç yanıtlar.** Ekran şu yanıtları göstermez (`lib/responseOrder.ts`):
    - ekrandakinden daha geri bir durumu anlatan yanıtlar: kampanyada onay ve revizyon numarası, takipte
      sonuçlanan mesaj sayısı;
    - aynı ilerlemedeyken ekrandakinden önce sorulmuş yanıtlar.
  - **Worker'lar.** 4 kopya (`QUEUE_WORKERS`). Komut `queue:work database --timeout=20`; `retry_after` 30 sn.
    Değerlendirme geri bildirimiyle `queue.stop_grace_period: 30s` eklendi (2026-12-11). Worker SIGTERM'de
    mevcut işi tamamlayıp yeni iş almadan çıkar. 30 sn, 20 sn'lik iş sınırının üstüne kapanış payı bırakır;
    iş sınırı ve kuyruğun 30 sn'lik rezervasyon süresi değişmez. `entrypoint.sh` komutu `exec` ile çalıştırır,
    PHP PID 1'dir ve `pcntl` açıktır. Bütün yığın Compose ile durdurulurken mevcut bağımlılık sırası worker'ı
    provider ve veritabanından önce durdurur. Bu ayar `kill -9`, makine kaybı veya daha kısa `stop -t` için
    garanti vermez; bu durumlarda kuyruk tekrar çalıştırma ve sabit gönderim anahtarı korunur.
    İlk tam yığın deneyi `APP_ENV=testing` ile yapıldı: worker, provider ve veritabanı normal kapanırken
    web `137` verdi; 15 sn tanımak bunu düzeltmedi ve deneme ayarı geri alındı. Son birleşik inceleme
    bu sonucun nedenini ayırdı: Laravel `runningUnitTests()` durumunda konsol sinyal işleyicilerini
    kapatır (`ArtisanServiceProvider`). Aynı sunucu `local` ortamında 0 koduyla kapandı. İzole tam
    yığında normal modla web ve sekiz worker'ın tamamı 0 ile çıktı (durdurma komutu 0,66 sn).
    Bu, devam eden uzun LLM/HTTP akışlarının tamamlanma garantisi değildir. Web, provider ve
    veritabanının kapanış ayarları değiştirilmedi.
  - **Uçtan uca ortam.** `compose.e2e.yaml` ve `make e2e`.
    - Ayrı proje adı kullanır: kendi veritabanı ve provider volume'ü vardır, host'a port açılmaz. Servisleri,
      veritabanının gerçekten bu ortamınki olduğunu doğrulamadan başlamaz (§7).
    - Yalnızca referans veri setiyle çalışır. Playwright konteyneri uygulamanın ağını paylaşır.
    - Bitince volume'leriyle silinir; geliştirme verisi etkilenmez.
- **Claude'un notu:**
  - İkinci turda bulunan hatalar. Her biri önce eski kodda kalan bir testle gösterildi, sonra düzeltildi:
    - `messages.subject` `varchar(255)` idi. 40 aile emojisi ekranda 40 karakterdir ama 280 kod noktasıdır, bu
      sütuna sığmaz. Onay 500 ile geri alınıyor, ekranda ham SQL hatası görünüyordu. Sütunlar yeni bir migration
      ile `text` yapıldı.
    - Mock provider gövdeyi 64 KB ile sınırlıyordu. 12.000 "ğ" JSON'da kaçışlı yazılınca yaklaşık 72 KB eder; mesaj
      400 alıp "başarısız" olurdu.
    - Cevabı kaybolan onayda ekran, kampanya onaylanmış olsa bile "Onay verilmedi" diyordu.
  - Üçüncü turda bulunan hatalar. Her biri önce eski kodda kalan bir testle gösterildi, sonra düzeltildi
    (`api.test.ts`, `tests/e2e/approval-answer.spec.ts`):
    - Gövdesi yarım kalan bir 200 başarı sayılıyordu. Uçtan uca testte eski ekran, onaylanmış kampanyanın takip
      ekranına geçmedi (test zaman aşımına uğradı).
    - Kontrol sorgusu ilk onaydan önce dönünce ekran, onay hâlâ işlenirken kırmızı bir hata gösteriyordu.
    - Kontroller bittiğinde onay hâlâ belirsizse ekran "Onay verilmedi" diyordu.
  - Onaylı kampanyanın önizlemesi saklanan kitleyle yapılır. Gönderimde atlanacak kişi (izni sonradan kalkan)
    önizlemede hâlâ görünür; atlama takip ekranında görünür.
  - Uçtan uca test, geç yanıtı gerçekten üretir: ilk takip yanıtı ("gönderiliyor", 4 bekleyen) gönderim bitene
    kadar tutulur ve sonra teslim edilir.
- **Durum:** Uygulandı, doğrulandı (PLAN Aşama 8 kanıtı, 2026-12-02).

### 10 Aralık 2026 geri bildirimi: izin ve gönderime alma

- **İstek ve gerekçe:** Kullanıcının onayladığı değerlendirme geri bildirimi, izin kontrolünün claim UPDATE'e
  alınmasını istiyor. Ayrı okuma ile UPDATE arasında başka bir oturum izin/adres değişikliğini kaydedebiliyordu;
  eski uygulama bu durumda hâlâ provider'ı çağırıyordu.
- **Uygulama:** `MessageSender::claim` kısa transaction içinde önce mesajı, sonra alıcıyı `FOR UPDATE NOWAIT`
  ile kilitler. Güncel izin, boş olmayan adres ve onaylanan adresle eşitlik kontrol edilir. Claim UPDATE de
  aynı uygunluk koşullarını ve deneme numarasını içerir. Başka worker'ın aldığı ya da sonuçlandırdığı mesaj
  değiştirilmez. Alıcı silinmişse veya kanal artık uygun değilse atlama nedeni kaydedilir.
- **Kilit doluysa:** Transaction geri alınır ve iş bir saniye sonra yeniden çalışacak şekilde bırakılır;
  gönderim ya da 429 sayacı artmaz. Yalnız PostgreSQL `55P03` bu yoldan ele alınır; başka veritabanı hataları
  mevcut kuyruk toparlanmasına aktarılır. Kota alma, bekleme ve HTTP sırasında bu transaction açık tutulmaz.
- **Sonuçlar:** Önceki bir gönderimin sonucu belirsizse izin iptali onu kesin `skipped` yapmaz; `unknown` kalır.
  Provider'ın kabul kaydını yazmak için izin yeniden şart koşulmaz. Böylece gönderim sırasında geri çekilen
  izin, gerçekten kabul edilmiş mesajın sonucunu gizlemez. Onaylı metin, adres, dil/varyant ve anahtar değişmez.
- **Sınır:** Gönderim hakkı claim transaction'ı tamamlandığında alınır. Bundan sonra geri çekilen izin, başlamış
  ya da başlamak üzere olan dış HTTP çağrısını geri alamaz; veritabanı kilidi HTTP boyunca tutulmaz.
- **Kanıt:** `DeliveryClaimTest`, mevcut worker ve zamanlama/iptal yarış testleri; komutlar ve sonuçlar
  PLAN'ın “İzin ve claim” kaydında. Yeni migration veya arayüz değişikliği yok.

## 18. Yeniden deneme, zaman aşımı ve yanıt kaybı (Aşama 10; Ö-12)

- **Karar (kullanıcı):** Geçici hatalarda sınırlı sayıda yeniden denenir. 429 gelirse istenen süre beklenir. Yanıt
  kaybolursa mesajın kabul edilip edilmediğine bakılır; sonuç bilinmiyorsa ekranda belirtilir.
  - İkinci tur (2026-12-02):
    - Aynı mesaj iki worker'a düşse, worker altıncı denemede kapansa ya da iş biterken veritabanı hata verse de
      gitmiş mesaj başarısız görünmez, mesaj beklemede takılı kalmaz ve 6 deneme aşılmaz.
    - Sağlayıcının bekle dediği süre kısaltılmaz; durum sorgusunda da.
    - Boş bir 200 cevabı başarılı sayılmaz.
  - Üçüncü tur (2026-12-02):
    - İş kuyruktan silindikten sonra sonuç yazılırken veritabanı hata verirse mesaj takılı kalmaz; veritabanı
      düzelince toparlanır. Bu, çalışan işlere dokunmadan ve çift gönderim yapmadan olur.
    - Sonucu öğrenilemeyen mesaj başarısız gösterilmez. Testte yalnızca `sent` yazımı değil, işi sonlandıran yazım
      da bozulur.
- **Dayanak:** Yukarıdaki davranışlar kullanıcının isteğidir. Şartname retry ayrıntılarını adaya bırakır (U-06).
- **Ek kararlar (Claude, Aşama 10).**
  - **Zaman aşımı.** Bağlantı için 1 sn, istek için 3 sn. Yavaş provider worker'ı süresiz bekletmez (GN-6).
  - **Sınıflandırma.**
    - Provider'ın mesaj kimliğini taşıyan 2xx: gönderildi. Kimliksiz 2xx (boş ya da bozuk gövde) kabulü
      kanıtlamaz; yanıtsız çağrı gibi ele alınır ve durumu sorgulanır.
    - 429: hız sınırı.
    - 5xx ve 408: geçici hata.
    - Diğer 4xx: kalıcı hata; yeniden denenmez (GN-8).
    - Yanıt yok (zaman aşımı, kopan bağlantı): belirsiz.
  - **Bekleme.** Geçici hatada üstel bekleme: 1, 2, 4, 8, 16 sn (en çok 30), her biri %50–100 arasında rastgele.
    En çok 6 sayılan gönderim denemesi; sonra sonucu bilinen ret `failed`, belirsiz sonuç `unknown` olur.
    İlk uygulamada 429 da deneme sayılıyordu; 10 Aralık geri bildirimiyle doğrudan gönderimin kaydedilen 429'u
    ayrı sayaca alındı ve bu bütçeden çıkarıldı (ayrıntı aşağıda).
  - **429.** `Retry-After` kadar beklenir (saniye ya da HTTP tarihi; yoksa 1 sn). Süre kısaltılmaz. Yalnızca
    mikro saniye hesabı taşmasın diye bir yılla sınırlanır; ilk sürümdeki 300 sn üst sınırı kaldırıldı. Durum
    sorgusuna gelen 429 da aynı şekilde işlenir. Bekleme bütün kanalı kapsar: süre dolana kadar hiçbir worker o
    kanalda çağrı yapmaz (§19). Erken dönen bir iş de mesajın bir sonraki deneme zamanından önce çağrı yapmaz.
  - **Süre sınırı.** Bir mesaj, satırı yazıldıktan (onaydan) 60 dakika sonra hâlâ açıksa, o andan sonra başlayan
    ilk çalıştırma çağrı yapmadan onu kapatır ("Gönderim süresi doldu."). Bekleme bu sınırdan sonra bitecekse
    mesaj beklemez, hemen kapatılır ve nedeni yazılır. Kapatılan mesaj `failed` olur; önceki bir çağrı yanıtsız
    kaldıysa ya da çağrının ortasında kalmışsa `unknown`.
  - **Bir mesaja aynı anda tek çağrı.** Her deneme numarasıyla alınır: "deneme sayısı hâlâ N ise N+1 yap"
    koşullu güncellemesi. İki çalıştırma aynı anda gelirse yalnızca biri alır; diğeri çağrı yapmaz ve `retry_after`
    sonra kontrol için geri döner. `sending` durumundaki bir mesaj, son değişikliğinin üzerinden `retry_after`
    (30 sn) geçmeden başka bir çalıştırma tarafından çağrılmaz. Worker'ın zaman aşımı (20 sn) canlı bir
    çalıştırmayı bundan önce durdurur. Kaydedilen doğrudan 429'lar hariç bir mesaja en çok 6 gönderim denemesi yapılır.
  - **Son denemede duran çalıştırma.** Bütçeden sayılan altıncı gönderimin ortasında worker ölürse ya da sonuç
    yazılamazsa yedinci sayılan gönderim yapılmaz; sonucun durum sorgusuyla öğrenilmesi denenir.
    Bulunursa `sent`, bulunamazsa `unknown`.
  - **Kim yazar.** Kabulü öğrenen her çalıştırma `sent` yazar. Diğer sonuçları yalnızca en son denemenin
    çalıştırması yazar; böylece eski bir çalıştırmanın cevabı, yolda olan yeni bir çağrının sonucunu ezemez.
  - **Veritabanı hatası.** Sonuç yazılırken veritabanı hata verirse iş 5, 15, 30 sn, sonra 30 sn'de bir yeniden
    çalışır; sayı sınırı yoktur. Mesaj `sending`'de kaldığı için sonraki çalıştırma aynı anahtarla yeniden çağırır
    (son denemedeyse durumu sorgular) ve provider ilk kabulü döner. Bu, işi sonlandıran yazım (`sent`, `failed`,
    `unknown`) için de geçerlidir: o da hata verirse iş kuyrukta kalır. Kuyruk kaydı yazım başarılı olduktan sonra
    silinir; silme hata verirse iş `retry_after` sonra yeniden çalışır ve sonuçlanmış mesajı görüp çıkar. Böylece
    açık her mesajın bir işi vardır; açık mesajları arayıp çalışan işlere dokunacak ayrı bir düzenek gerekmez.
  - **Yanıt kaybı.** Yanıt alınamazsa aynı anahtarla durum sorgulanır. Mesaj bulunursa `sent` olur. Bulunamazsa
    bu kanıt sayılmaz, çünkü yanıtsız çağrı provider'da hâlâ işleniyor olabilir. Mesaj "sonucu bilinmiyor" diye
    işaretlenir ve aynı anahtarla yeniden denenir. Provider bir anahtarı bir kez kabul ettiği için bu tekrar her
    zaman güvenlidir.
  - **Kesin "başarısız" ve "atlandı".** Bu iki durum, provider'ın mesajı hiç almadığını söyler. Bir çağrı yanıtsız
    kaldıysa ya da çağrı ortasında worker öldüyse bu artık söylenemez. Sonraki bir çağrı kabulü öğrenmezse mesaj
    `unknown` olur. Bu, denemeler bittiğinde, kalıcı bir ret (4xx) geldiğinde ve izin kontrolü kanalı atladığında
    da geçerlidir; atlama nedeni yine kaydedilir. Takip ekranı `unknown` mesajlar için ayrıca uyarır: ulaşmış
    olabilirler; ikinci kez gönderme riski alınmadı.
  - **İşin sınırları.** Deneme bütçesi (doğrudan 429'lar hariç en çok 6 gönderim denemesi) ve süre sınırı mesajda tutulur. İşin kendi deneme ya da süre
    sınırı yoktur (`$tries = 0`): mesaj sonuçlanmadan kuyruktan çıkmaz. İş yine de dışarıdan sonlandırılırsa
    (örneğin elle) `failed()` mesajı kapatır: çağrının ortasında kalmışsa `unknown`, değilse `failed`.
  - **Worker çökmesi.** İş `retry_after` (30 sn) sonra başka bir worker'a geçer. Mesaj `sending`'de kalmışsa
    sonucu bilinmiyor diye işaretlenir ve aynı anahtarla yeniden çağrılır.
- **Claude'un notu:**
  - `queue:work` varsayılanı `--tries=1`'dir (§3); `SendMessage`'ın `$tries = 0` değeri bunu geçersiz kılar. Hız
    sınırı yüzünden kuyruğa geri dönmek mesajın denemesinden düşmez.
  - Sınırsız tekrarın bedeli: her çalıştırmada aynı istisnayı atan bir kod hatası, işi 30 sn'de bir yeniden
    çalıştırır. Hata süre sınırı kontrolünden sonraysa mesaj 60 dakikada kapatılır ve iş biter. Kontrolden önceyse
    ya da kapatma yazımının kendisindeyse iş kuyrukta dönmeye devam eder. Bu işleri görünür kılan metrics ve health
    kontrolleri daha sonra §21'de eklendi: art arda en az 3 hata veren işler sayılır ve health uyarı verir
    (Ö-16, Ö-17 karara bağlandı).
  - Deneylerde yanıtı kaybolan çağrıların hiçbiri `unknown` kalmadı: sonucu durum sorgusu ya da aynı anahtarla
    yeniden gönderim öğrendi (PLAN Aşama 10). `unknown` yolu feature testinde doğrulandı.
  - **Çözülmedi: deneyin 3. çalıştırması.** O çalıştırmada 2 mesaj "başarısız" görünürken provider onları kabul
    etmişti. Çift gönderim olmamıştı; yanlış olan rapordu. Nedeni bulunamadı, çünkü yığın deneyin sonunda
    kayıtlarıyla silinmişti. Kodda bu sonuca götürebilecek iki yol bulundu ve düzeltildi:
    - İlk sürüm, durum sorgusundaki 404'ü "kesin gitmedi" sayıyordu. Oysa yavaş bir çağrı sorgu sırasında hâlâ
      işleniyor olabilir.
    - Kalıcı ret, önceki belirsiz denemeye bakmadan mesajı "başarısız" yapıyordu. Mock provider da kabul ettiği
      anahtarı rastgele reddedebiliyordu.

    3. çalıştırmadaki hatanın bu yollardan geldiği kanıtlanmadı. Sonraki çalıştırmalarda (5–8) tekrar görülmemesi
    de bunu kanıtlamaz. Üçüncü turda da neden bulunamadı; madde açık kalır. Deney artık her çalıştırmanın
    kayıtlarını saklıyor (PLAN Aşama 10).
  - İkinci turda bulunan hatalar. Her biri önce eski kodda kalan bir testle gösterildi, sonra düzeltildi:
    - Altıncı denemede ölen worker'dan sonra yedinci çağrı yapılıyordu.
    - Aynı mesaja aynı anda iki çalıştırma gelince ikisi de çağrı yapıyordu. Deneme sayısı da eksik sayılıyordu.
    - Hız sınırı slotu beklenirken geri çekilen izin çağrıyı durdurmuyordu.
    - `Retry-After` 300 sn ile kısaltılıyordu. Durum sorgusunun 429'u ise yok sayılıyordu.
    - Boş bir 200 "gönderildi" sayılıyordu.
  - Test düzeneği: `RunsQueue`, Laravel'in gerçek worker'ını `queue:work`'ün varsayılanlarıyla (tek deneme, cache)
    çalıştırır. İkinci turda cache eksikti; bu yüzden o zamanki `maxExceptions` sınırı testlerde hiç devreye
    girmemişti.
  - Üçüncü turda bulunan hata. Önce eski kodda kalan bir testle gösterildi, sonra düzeltildi
    (`DeliveryConcurrencyTest`): iş sonlanınca (`maxExceptions` ya da süre sınırı) kuyruk kaydı siliniyordu. Testte
    bir veritabanı tetikleyicisi, sonuç yazımını ve işi sonlandıran yazımı birlikte bozdu: eski kodda bir mesaj
    işi olmadan açık kaldı. İkinci turdaki "kalan risk" notu bu durumdu. Düzeltmeden sonra iş, veritabanı düzelene
    kadar kuyrukta kaldı; sonra mesaj `sent` oldu, provider'da tek kabul ve en çok 6 çağrıyla.
- **Durum:** Uygulandı, doğrulandı (PLAN Aşama 10 kanıtı, 2026-12-02).

### 10 Aralık 2026 geri bildirimi: 429 ve deneme bütçesi

- **Karar ve gerekçe:** Kullanıcının ilettiği değerlendirme geri bildirimi doğrultusunda provider'ın doğrudan
  gönderime verdiği 429, altı denemelik hakkı tüketmez. Provider'ın bekleme isteği ayrı sayılır; geçici hata ve
  yanıtsız gönderimler mevcut sınırlı retry davranışını korur. Bu değişiklik Claude API retry ayarını değiştirmez.
- `attempts`, worker'ın denemeyi sahiplenmesinde kullanılan sürekli artan numaradır; geri alınmaz veya yeniden
  kullanılmaz. `rate_limited_attempts` yalnızca doğrudan gönderimin kalıcı olarak kaydedilen 429 yanıtlarını
  sayar. Bütçe ve hata beklemesi `attempts - rate_limited_attempts` üzerinden hesaplanır.
- 429 sayacı ile sonraki durum tek koşullu yazımda güncellenir. Deneme numarası aynı ve durum `sending`
  olmalıdır; eski worker'ın geç cevabı yeni denemeye hak kazandıramaz. Yanıt kaydedilmeden worker ya da DB
  durursa 429 doğrulanmış sayılmaz; belirsiz gönderimin mevcut güvenli toparlanma yolu kullanılır.
- Durum sorgusunun 429'u kanalı bekletir, fakat öncesindeki yanıtsız gönderimin sonucunu açıklamadığı için o
  gönderimi bütçeden çıkarmaz. Bütün çağrı türlerinin 429 toplamı mevcut provider çağrı metriklerinde kalır.
- Ortak kanal kotası, `Retry-After`, değişmeyen idempotency anahtarı ve gönderim başlangıcından itibaren
  60 dakikalık süre sınırı korunur. Bekleme süre sınırını aşarsa mesaj açık bırakılmaz; önceki sonuç belirsizse
  `unknown`, değilse `failed` olur. 429 beklerken izin/adres kontrolü mevcut şekilde yeniden yapılır.
- Takip API'si toplam `attempts`, ayrı `rate_limited_attempts` ve bütçeden sayılan `counted_attempts` alanlarını
  verir. Mesaj satırı sayılan denemeyi ve 429 sayısını ayrı gösterir; toplam deneme bilgisi açıklamada kalır.
- **Eski veri:** Migration yeni sayacı sıfırla ekler. Eski 429'lar eksik olabilecek izleme kayıtlarından tahmin
  edilmez; önceki durumlar, metinler, deneme sayıları ve kuyruk işleri değiştirilmez, bitmiş gönderimler açılmaz.
- **Doğrulama:** Odaklı backend, eşzamanlı worker ve tarayıcı sonuçları PLAN'ın “429 deneme bütçesi” kaydındadır.

## 19. Hız sınırı (Aşama 11; Ö-13)

- **Karar (kullanıcı):** Yeniden denemeler dahil bütün kampanyalar ve worker'lar aynı kanal sınırını paylaşır.
  Kanal başına saniyede en çok 100 çağrı yapılır.
  - Üçüncü tur (2026-12-02): Bir worker sırasını alıp beklerken başka bir worker 429 alırsa, bekleyen worker erken
    göndermez. Bu, iki worker aynı anda çalıştırılarak gösterilir.
  - Teslim provası (2026-12-04): Sınır ayardan (`DELIVERY_RATE_LIMIT`) 100'ün üstüne çıkarılabiliyordu. 100'ün
    üstündeki değerler reddedilir ve bu küçük bir testle doğrulanır.
- **Gerekçe:** Sınır şartnamedendir (R-10). Sınırın kanal başına toplam olmasına kullanıcı karar verdi (U-07).
  100'ün üstünün reddedilmesi de kullanıcının isteğidir: şartnamedeki sınır bir tavandır ve ayarla aşılmamalıdır.
- **Ek kararlar (Claude, Aşama 11).**
  - **Çağrı takvimi.** Veritabanında kanal başına tek satır bir sonraki boş çağrı zamanını tutar
    (`channel_rate_limits`). Worker sırayla şunları yapar:
    1. satırı kilitler;
    2. saati, kilidi aldıktan sonra okur;
    3. sıradaki zamanı alır ve sonrakini (1000 ms + 50 ms pay) / 100 = 10,5 ms ileri yazar;
    4. kilidi bırakır ve o ana kadar bekler.

    Böylece herhangi bir 1 saniyede en çok 96, herhangi bir 1,05 saniyede en çok 100 çağrı başlar. 50 ms'lik pay,
    zamanın alınmasıyla çağrının provider'a varması arasındaki gecikme içindir.
  - **Uzak zaman.** Sıradaki zaman 1 sn'den uzaksa alınmaz. İş o süre sonra kuyruğa geri döner; bu bir deneme
    sayılmaz ve worker boşuna beklemez.
  - **Kapsam.** Durum sorguları da çağrıdır ve aynı sınırdan geçer. 429, durum sorgusundan gelse de kanalın
    sıradaki zamanını `Retry-After` kadar ileri iter.
  - **429 sırasında beklenen slot (üçüncü tur).** 429, kanal satırına ayrıca bir duraklama bitişi yazar
    (`paused_until_us`; mevcut değerden erkene çekilmez). Slotunu daha önce almış ve beklemekte olan bir worker,
    beklemesi bitince bu değere bakar. Duraklama sürüyorsa slot geçersiz sayılır: çağrı yapılmaz, deneme sayılmaz
    ve iş kalan süre sonra kuyruğa döner.
  - Redis eklenmedi (§3).
  - **Ayarın kontrolü (teslim provası).** `ChannelRateLimiter::perSecond()` yalnızca 1–100 arasını kabul eder.
    Değer kırpılmaz; uygulama ve worker'lar açılışta hata verip durur (`AppServiceProvider`). 1'den küçük değerler de
    reddedilir; önceki kod bunları sessizce 1'e çekiyordu.
  - **Negatif güvenlik payı düzeltmesi (kullanıcı onayı, 2026-12-11).**
    `DELIVERY_RATE_LIMIT_MARGIN_MS` negatif olamaz. `-1000` değeri çağrı aralığını sıfıra indirerek üst sınırı
    etkisiz bırakabildiği için `ChannelRateLimiter::marginMs()` hem açılışta hem slot alınmadan önce doğrulanır.
    Hatalı değerde uygulama ve worker durur; kota tablosuna yazılmaz. Varsayılan 50 ms korunur; geçerli
    0, 50 ve 250 ms değerlerinin aralıkları değişmez. Kalıcı test eski kodda başarısız, düzeltmeden sonra
    başarılıdır (`ChannelRateLimiterTest`; PLAN'daki güvenlik payı doğrulaması).
- **Claude'un notu:**
  - Sınır, çağrı başlangıcına uygulanır. Ölçüm ise provider'ın gördüğü varış zamanlarıyla yapılır; ikisi arasındaki
    fark 50 ms'lik payı aşarsa provider 1 saniyede 100'den fazla çağrı görebilir. Deneylerde görmedi (PLAN Aşama 11).
  - Tek satır bir darboğazdır: kanal başına 100/sn için yeterlidir, çok daha yüksek hızlar için değil.
  - Üçüncü turda bulunan hata. Önce eski kodda kalan bir testle gösterildi, sonra düzeltildi
    (`DeliveryConcurrencyTest`, kendi oturumları olan iki süreç aynı anda): slotunu alıp bekleyen worker, diğerinin
    çağrısı 429 aldıktan sonra da çağrı yapıyordu. Eski kodda provider 2 çağrı aldı, düzeltmeden sonra 1. Bekleyen
    worker çağrı yapmadan, `Retry-After` dolduktan sonraya döndü.
  - Duraklama kontrolü çağrıdan hemen öncedir. Kontrolle çağrı arasındaki birkaç milisaniyede gelen 429 o çağrıyı
    durduramaz.
  - İlk sürüm saati kilidi almadan önce okuyordu. Kilidi bekleyen bir worker bayat saatle hesap yapınca iki çağrı
    10,5 ms'den yakın düşebilir. Çok süreçli testte toplam süre beklenenden kısa çıktı; saat kilitten sonra
    okununca düzeldi.
- **Durum:** Uygulandı, doğrulandı (PLAN Aşama 11 kanıtı, 2026-12-02). Ayarın 100 ile sınırlanması doğrulandı
  (PLAN Aşama 18 kanıtı, 2026-12-04). Negatif güvenlik payının açılışta ve slot alımında reddi de doğrulandı
  (PLAN güvenlik payı düzeltmesi, 2026-12-11).

## 20. Gerçek Claude entegrasyonu (Aşama 9; Ö-02, Ö-04, Ö-07, Ö-21, Ö-22, Ö-23)

- **Karar (kullanıcı, 2026-12-02):**
  - **Mod (Ö-23):** Hangi modelle çalışıldığı açık bir ayardır (`ANTHROPIC_MODE`: `fake` ya da `real`). Varsayılan
    mock'tur. Gerçek mod seçiliyken anahtar eksik ya da hatalıysa anlaşılır bir hata gösterilir. Gerçek modda bir
    hata olursa uygulama sessizce mock'a dönmez. Ekranda hangi modda olunduğu görünür.
  - **Model:** Sonnet ile başlanır (`claude-sonnet-5-5`); model ayarlardan değiştirilebilir (`ANTHROPIC_MODEL`).
  - **Anahtar:** Yalnızca backend'de tutulur. Anahtarsız testler çalışmaya devam eder.
  - **Değişmeyenler:** Kitleyi yine backend hesaplar. İçerik ekrana akmaya devam eder. Aynı doğrulamalar sürer.
    Desteklenmeyen istekler atlanmaz (§14).
  - **Belirsiz brief (Ö-07):** Hedef kitle ya da teklif belirsizse sistem kriter uydurmaz. Neyin eksik olduğu
    anlaşılır biçimde gösterilir, kullanıcı brief'i düzenleyip yeniden dener. Netleşmeden kitle ve taslak hazır
    sayılmaz. Yalnızca üslup belirtilmemişse durulmaz; nötr bir dil kullanılır. Yeni bir soru-cevap ekranı eklenmez.
  - **Bağlantı/hata tekrarı (Ö-04):** Her model çağrısı, ilk deneme dahil en fazla 2 HTTP denemesi yapar. SDK'nın
    ayrıca tekrar etmesi kapalıdır. Akış başladıktan sonra bağlantı tekrarı yapılmaz. Tamamlanmış geçersiz yanıtın
    düzeltilmesi bundan ayrıdır (§15): ilk iki model çağrısına en fazla iki düzeltme çağrısı eklenebilir; toplam
    en fazla dört model çağrısı / sekiz HTTP denemesi. Bekleme süresi her çağrı için sınırlıdır.
    Sağlayıcının istediği bekleme bu sınıra sığmıyorsa erken tekrar denenmez; anlaşılır bir hata gösterilir. Token
    sınırına takılan yarım yanıt başarılı sayılmaz.
  - **Süreler (kullanıcı, 2026-12-02):** İki ayrı süre vardır. 60 sn, bağlantının kurulması ve yanıtın başlaması
    içindir; tekrar denemeler de buna dahildir. 180 sn, yanıt başladıktan sonra içerik akışının tamamlanması
    içindir.
  - **Onaylanan teknik öneri (Ö-02, Ö-21, Ö-22):**
    - İki çağrıda da yapılandırılmış çıktı (JSON şeması) istenir.
    - `effort` `low` olur.
    - `max_tokens` segment çağrısında 4.000, içerik çağrısında 8.000 olur.
    - 429, 529 ve 5xx'te `Retry-After`'a uyarak yeniden denenir; akış başladıktan sonra denenmez.
    - Brief, prompt'ta veri olarak ayrılır.

    Gerçek denemeden sonra (2026-12-03) kullanıcı mevcut token sınırlarının korunmasına karar verdi.
  - **Denemeler:** Maliyete çok dikkat edilir. Gerçek denemeler birkaç kısa örnekle sınırlı tutulur ve kullanılan
    token'lar bildirilir. Yanlış anahtar, 429, yarım yanıt ve iptal gibi durumlar kontrol edilir. Başarısız bir
    deneme yalnızca ekrana yazılıp geçilmez: sonuç başarısız görünür ve kayıtları saklanır (2026-12-02). Token
    bilgisi gelmeyen bir çağrı (ör. iptal edilen) harcamamış sayılmaz (2026-12-02).
- **Gerekçe:**
  - Varsayılanın mock olması: "anahtarsız demo çalışabilsin".
  - Maliyet: kullanıcının hesabı kısıtlı.
  - Sonnet: maliyet ile kalite arasında denge (kullanıcı, 2026-12-04; §8).
  - Anahtarın `.env`'den okunması şartnamedendir (R-21).
- **Ek kararlar (Claude, Aşama 9).**
  - **Hata kodları.** `error` olayının kodları:
    - `needs_changes`: brief'te desteklenmeyen ya da belirsiz kısım var. Aşama 6'daki `unsupported` kodunun yerini
      alır. Olay iki listeyi taşır: `unsupported` (`request`, `reason`) ve `unclear` (`part`: `audience` ya da
      `offer`, `request`, `missing`).
    - `configuration`: anahtar yok, 401, 403, model bulunamadı (404), 400, tanınmayan mod ya da `effort`.
    - `account`: 402 ya da harcama limiti doldu (429 içinde `enforced_spend_limit_reached` /
      `contract_spend_limit_reached`).
    - `rate_limited`: 429; `retry_after` (sn) biliniyorsa olayda yer alır.
    - `refused`: `stop_reason: refusal`; kategori mesajda yer alır.
    - `unavailable`: 5xx, 529, 408, 409, bağlantı hatası ya da yanıtın 60 sn içinde başlamaması.
    - `incomplete`: `max_tokens`, `message_stop` gelmeden biten akış, akış içinde gelen hata, başladıktan sonra
      180 sn içinde bitmeyen ya da 30 sn sessiz kalan yanıt.
    - `invalid_output`: Aşama 6'daki gibi.
  - **Segment yanıtı.** Yanıtta her zaman dört alan bulunur:
    `{"status": "ok" | "needs_changes", "rule": {…} | null, "unsupported": [...], "unclear": [...]}`. Backend
    tutarlılığı ayrıca denetler:
    - `ok` yanıtında kural dolu, iki liste boş olmalıdır;
    - `needs_changes` yanıtında kural `null` olmalı, en az bir sorun listelenmelidir.

    Böylece "ok" yanıtı içinde bir sorun saklanamaz ve "needs_changes" yanıtındaki bir kural hiçbir zaman
    kullanılamaz. Sahte servis de aynı biçimde yanıt verir ve bir belirsiz brief örneği kazandı ("Sadık
    müşterilere bir şeyler gönder.").
  - **Yeniden deneme ayrıntıları.**
    - SDK'nın kendi yeniden denemesi kapalıdır (`maxRetries: 0`). SDK `Retry-After`'ı üst sınırsız bekler ve
      deneme sayısını kendisi tutar; sayı ve bekleme `App\Generation\Claude` içinde sayılır.
    - Her deneme 60 sn'lik bütçenin kalanını alır. Başlık yoksa 1 sn beklenir. Tekrar, istenen bekleme ve deneme
      için en az 1 sn kalanına sığıyorsa yapılır.
    - Yeniden denenenler: 429 (harcama limiti hariç), 408, 409, 5xx, 529, bağlantı hatası ve zaman aşımı. 400,
      401, 402, 403 ve 404 denenmez. `x-should-retry: false` gelirse hiç denenmez.
  - **Zaman aşımları.** SDK zaman aşımı uygulamaz ("timeout is enforced by the caller-supplied transport"). Bu
    yüzden her deneme kendi Guzzle taşıyıcısıyla (`ClaudeHttp`) gider:
    - bağlantı için en çok 5 sn;
    - yanıtın başlamasına kadar bütçenin kalanı; segment yanıtı akmadığı için onun tamamı da bu sürede gelmelidir;
    - içerik yanıtı başladıktan sonra tamamı için 180 sn, iki parça arasında en çok 30 sn.

    Guzzle'ın `timeout`'u akışlı istekte yalnızca yanıt başlıkları gelene kadar geçerlidir; gövdenin toplam
    süresini sınırlamaz. 180 sn bu yüzden `AnswerTimeLimit` ile uygulanır: sayaç başlıklar gelince başlar ve her
    okumadan önce bakılır. Bir okuma en çok 30 sn beklediği için sessiz bir yanıt sınırı en çok bu kadar aşabilir.

    İlk sürümde içerik çağrısı Guzzle'a `timeout` olarak 180 sn veriyordu. Bu yüzden yanıtın başlaması 60 sn'lik
    bütçeyle değil, 180 sn ve 30 sn sessizlik sınırıyla bekleniyordu; yanıt başladıktan sonra da toplam bir sınır
    yoktu. Kullanıcı süreleri sorunca bulundu ve düzeltildi (`ClaudeTimeLimitsTest`).
  - **İptal.** İçerik akışında modelden metin dışı bir olay gelince (blok başlangıcı, düşünme gibi) ekrana boş bir
    satır yazılır. Böylece tarayıcı kapanmışsa PHP bunu metin başlamadan da fark eder ve Claude bağlantısı kapanır.
    NDJSON okuyucuları boş satırı atlar (§5). İptal edilen çağrı da günlüğe yazılır (`aborted_by_client`).
  - **Kayıt.** Her model çağrısı için bir `claude.call` günlük satırı yazılır: mod, model, aşama, deneme sayısı,
    sonuç, giriş/çıkış token'ı, ilk metne kadar geçen süre ve toplam süre. Anahtar yazılmaz. `usage` token'ların
    ne kadar kesin olduğunu söyler:
    - `complete`: Claude kullanımın tamamını bildirdi;
    - `none`: her deneme bir hata durumuyla reddedildi, üretim olmadı;
    - `incomplete`: çağrı Claude kullanımı bildirmeden bitti (iptal, kesilme, süre aşımı). Claude çıkış
      token'larını yanıtın sonunda bildirdiği için gerçek kullanım görünen sayıdan fazla olabilir; bilinmeyen sayı
      sıfır sayılmaz. Deneme betiği böyle çağrılarda "?" yazar, toplamı "en az" diye verir.
  - **Prompt.** Brief `<brief>` etiketleri arasında gider; içindeki `<brief>`, `</brief>`, `<audience>` etiketleri
    silinir. `thinking` alanı gönderilmez; modelin varsayılanı `effort: low` ile kullanılır.
  - **Ekran.** Sayfa, modu ve modeli bir `<meta>` etiketiyle bildirir: "Mock" ya da "Gerçek Claude ·
    `claude-sonnet-5-5`". Anahtar sayfaya hiçbir biçimde girmez. Gerçek mod anahtarsızsa ekran bunu da söyler.
  - **Testler ve izole yığın.** `phpunit.xml` modu `fake`, anahtarı boş ve modeli `claude-sonnet-5-5` olarak
    sabitler. İzole e2e yığını (`compose.e2e.yaml`) `.env` ne derse desin sahte servisle çalışır. Gerçek mod
    yalnızca `tests/Experiments/claude-real.sh` ile açılır; bu betik `CONFIRM_REAL_CLAUDE=1` olmadan çalışmaz.
    İzole yığın günlüğünü artık geliştirme günlük dosyasına değil, konteyner çıktısına yazar.
- **Karar (kullanıcı, 2026-12-05): canlı değerlendirme (Aşama 18).** Codex'in önerdiği canlı Claude değerlendirmesi
  yapılır:
  - mevcut deneme betiği (`claude-real.sh`) genişletilir, ayrı bir test sistemi kurulmaz;
  - beklenen sonuçlar koşudan önce yazılır (`tests/Experiments/LiveEval/live-eval.json`), koşu izole ortamda yapılır;
  - bir A/B kampanyası tarayıcıda üretilir, İngilizce metni düzenlenir ve mock provider'a doğru dil ve varyantla
    ulaştığı kontrol edilir;
  - bütün gerçek çağrılar için 1 $ sınır vardır. Bütçeye sığmayan koşu başlatılmaz; başarısız bir koşu geçene kadar
    tekrarlanmaz;
  - kullanımı bilinmeyen koşu (çağrı günlüğü yok, boş, bozuk ya da eksik; ya da Claude kullanımı tam bildirmemiş)
    sıfır sayılmaz: ayrılan bütçesinin tamamı harcanmış sayılır ve yeni çağrı yapılmaz (kullanıcının sonraki isteği,
    aynı gün);
  - modelin yanlış cevabı ile backend'in onu engellemesi ayrı raporlanır;
  - **11 Aralık değerlendirme düzeltmesi:** birkaç İngilizce sözcüğün veya Türkçe harfin varlığı kesin dil
    ölçütü değildir. Bu kestirmeler kaldırıldı; teklif/kod, alan, kural, uzunluk ve değişken kontrolleri kaldı.
    Her TR/EN alanı kaydedilir; dil ve akıcılık incelemesi yapılmadan model sonucu `REVIEW REQUIRED`
    (çıkış 6) olur. `<run>-language.json` içinde her alana `pass/fail` ve gerekçe yazılır;
    `LiveEval/review.php` aynı kayıtları ücretsiz ve çevrimdışı değerlendirir. Koşu kimliği, metin özeti ve
    alanlar eşleşmelidir. İnceleme otomatik hatayı geçersiz kılamaz; ilk rapor ve bütçe kayıtları korunur.
    Gerekçe: doğru İngilizceyi yanlış reddeden, karışık dili ise geçirebilen kelime listesinin yerine
    değerlendirilmemiş dil kalitesini açıkça göstermek.
  - bir hata bulunursa önce anahtarsız kalıcı test eklenir, sonra düzeltilir.

  Gerekçe (kullanıcı):
  - Mevcut betik genişletildi, çünkü ayrı bir sistem aynı işi tekrar çıkarırdı.
  - Beklenenler önceden yazıldı ki sonuca göre değiştirilmesin.
  - Model ve backend ayrı raporlanır, çünkü modelin doğruluğu ile backend'in koruması ayrı şeylerdir.
  - Önce anahtarsız test ve ücretsiz prova, çünkü hatalar ücretsiz yakalanmalı.
  - Bütçe sınırı, tekrar yasağı ve bilinmeyen kullanımın sıfır sayılmaması: hesap kısıtlı ("maliyete çok çok dikkat
    et").
- **Claude'un notu:**
  - Gerçek bir 429, 529 ya da 5xx ucuza üretilemez. Bu durumlar yalnızca SDK'nın HTTP katmanı taklit edilerek test
    edildi (`ClaudeCallTest`).
  - Bağlantı kapanınca uygulama okumayı bırakır. Bağlantı kesildikten sonra Claude tarafında üretimin ve
    ücretlendirmenin ne zaman durduğunu uygulama göremez. Kesin kullanım için Claude Console'un kullanım sayfasına
    bakmak gerekir.
  - Yapılandırılmış çıktıda şema ilk istekte derlenir, sonra bir süre önbellekte kalır. İlk isteğin daha yavaş
    olması beklenir.
  - Kullanıcı "1 dolar taban" dedi; bunu bütün gerçek çağrılar için üst sınır olarak okudum. Kullanıcıya ayrıca
    sorulmadı, raporda söylendi.
  - Canlı değerlendirmede her koşudan önce en kötü durumun maliyeti ayrılır: koşunun yapabileceği her çağrı (yalnızca
    kitle çağrısı beklenen koşularda içerik çağrısı da), iki deneme, tam girdi ve `max_tokens`. Harcanan, koşu başına
    ayrılanın yüzde 2–7'si oldu. On koşu bir örnektir; modelin ne sıklıkla hata yaptığını ölçmez.
- **Durum:** Uygulandı, doğrulandı. Anahtarsız testler ve uydurma anahtarla gerçek API (2026-12-02); gerçek
  anahtarla tek deneme (2026-12-03): sekiz kontrolün hepsi geçti, en az 0,0359 $ (PLAN Aşama 9 kanıtı). Token
  sınırları bu denemeden sonra korundu (Ö-21). Canlı değerlendirme (2026-12-05): 10 koşu ve 16
  çağrının hepsi beklenen sonucu verdi, yaklaşık 0,109 $ (PLAN Aşama 18 kanıtı).

## 21. Metrics ve health (Aşama 12; Ö-16, Ö-17)

- **Karar (kullanıcı, 2026-12-03):** Health ve metrics eklenir. Kanal bazında gönderimler, yeniden denemeler, 429'lar,
  sonucu bilinmeyen ya da takılan işler ve provider kayıtlarıyla uyuşmazlıklar görülebilmelidir. Mevcut yapı
  üzerinden ilerlenir. Kapsam, kullanıcının 2026-12-02'de Aşama 12'ye yazdırdığı görünmeyen durumlardır (PLAN
  Aşama 12).
- **Gerekçe:** Metrics ve health şartnamededir (R-15, R-16); gösterilecek durumları kullanıcı belirledi.
- **Karar (kullanıcı, 2026-12-03, kendi denemesinden sonra):** JSON metrics ve aşağıdaki eşikler uygun. Üç düzeltme
  istendi. Gerekçeleri, kullanıcının denemede gördükleridir:
  - **Kontrollerin süre sınırı olur.** Veritabanı durunca health'in yanıtı 25–56 sn gecikti, ekran da eski yeşil
    "Sistem sağlıklı"yı göstermeye devam etti. Güncel duruma ulaşılamadığında ekran bunu söyler; health, yavaş
    metrics isteğini beklemez.
  - **Liste çağrısındaki 429 kanalı bekletir.** Provider listesini alırken gelen 429'un Retry-After'ı ortak kanal
    beklemesine uygulanmıyordu. Bu yol da bildirilen süreye uyar.
  - **Bozuk liste karşılaştırma sayılmaz.** Listede kimliği eksik bir kayıt atlanıyor ve yanlış bir uyuşmazlık
    gösteriliyordu. Bozuk yanıt "karşılaştırma yapılmadı" olarak gösterilir.
- **Ek kararlar (Claude, Aşama 12).** Format ve eşikler kullanıcının onayını aldı (yukarıda).
  - **Format ve adresler.** `GET /api/metrics` (`{data: …}`) ve `GET /api/health` JSON döner; API zaten JSON'dır.
    Prometheus metin biçimi sunulmaz. Canlılık için Laravel'in `/up`'ı olduğu gibi kalır.
  - **Hazır olma (`/api/health`).** Üç kontrol yapılır:
    - `database`: 3 sn içinde `select 1`'e yanıt vermezse durum `unhealthy` olur (HTTP 503) ve başka kontrol
      yapılmaz. Soru, uygulamanın bağlantı ayarlarıyla ayrı bir PHP sürecinde sorulur (`DatabaseProbe`); süre dolunca
      süreç durdurulur. Böylece bekleme, ad çözümlemesinde, bağlantıda ya da cevapta olsun, sınırlı kalır. İsteğin
      kendi içinde bu bekleme kesilemiyordu (Claude'un notu).
    - Öteki iki kontrolün her sorgusu da en çok 3 sn sürer (`statement_timeout`).
    - `queue`: sırası gelmiş bir iş 60 sn'den uzun bekliyorsa ya da durmuş bir worker'da kalmış iş varsa uyarı.
    - `delivery`: art arda en az 3 kez hata veren bir iş ya da 60 dakikalık süreyi geçtiği hâlde açık bir mesaj varsa
      uyarı.

    Uyarıda durum `degraded` olur (HTTP 200): uygulama çalışır, gönderime bakmak gerekir.
  - **Metrics içeriği.** Her istekte tablolardan hesaplanır.
    - Kanal başına: mesajlar durumlarına göre, deneme sayısı ve yeniden denenen mesajlar. Provider çağrıları
      sonuçlarına göre: 429, yanıtsız, geçici hata, kalıcı ret, durum sorgusu. Çağrı hızı: son 10 sn ortalaması ve
      son 5 dakikadaki herhangi bir 1 saniyenin en yüksek değeri. 429 duraklaması sürüyorsa bitiş zamanı.
    - Kuyruk: bekleyen, zamanı gelmemiş ve çalışan işler, en eski bekleyenin yaşı, durmuş worker'da kalan işler,
      başarısız işler ve hata veren işlerin listesi.
    - Gönderim: açık, süresi geçmiş ve sonucu bilinmeyen mesajlar.
    - Provider karşılaştırmasının özeti.
  - **Çağrı kaydı.** `ProviderClient` her çağrıyı yanıtından sonra `provider_calls` tablosuna yazar: kanal, kampanya,
    mesaj, tür, sonuç, HTTP durumu, süre ve başlangıç zamanı (uygulamanın saatiyle, mikro saniye). Kayıt yazılamazsa
    hata raporlanır, gönderim sürer. Bu aşamadan önceki çağrılar kayıtta yoktur.
  - **Kuyrukta dönen işler.** `SendMessage` vazgeçmediği için (§18) her çalıştırmada hata veren bir iş başka türlü
    görünmez. Kuyruğun `JobExceptionOccurred` olayı işi uuid'iyle `queue_job_errors` tablosuna yazar: art arda kaç
    çalıştırmanın hata verdiği ve son hata. İşin hatasız biten ilk çalıştırması (`JobProcessed`) satırı siler. Art
    arda 3 hata "döngüde" sayılır; yalnızca hâlâ kuyrukta olan işler gösterilir.
  - **Provider karşılaştırması.** Yalnızca gönderimi biten kampanyalar karşılaştırılır.
    - Provider'ın kabul ettiği mesajlar listesi (`GET /v1/messages`) yerel mesajlarla karşılaştırılır. Her provider
      çağrısı gibi bu çağrı da kanal sınırından slot alır (§19). Bu çağrıya gelen 429, gönderimdeki 429 gibi bütün
      kanalı Retry-After süresince bekletir (§18). O süre geçmeden karşılaştırma için de provider'a sorulmaz.
    - Liste ya bütünüyle kullanılır ya hiç kullanılmaz. Şu durumlarda karşılaştırma yapılmaz, nedeni yazılır,
      uyuşmazlık sayısı boş kalır:
      - `data` bir liste değilse;
      - bir kayıt okunamıyorsa, provider kimliği ya da idempotency anahtarı eksik ya da boşsa;
      - kayıt başka bir kanala ya da kampanyaya aitse;
      - aynı anahtar iki kez listelenmişse.

      Böyle bir kaydı atlamak onu yanlış bir uyuşmazlığa çevirirdi ya da gerçek bir farkı gizlerdi.
    - Uyuşmazlık sayılanlar: bizde `failed` ya da `skipped` olup provider'ın kabul ettiği mesaj; bizde `sent` olup
      provider'da olmayan ya da kimliği farklı mesaj; provider'da olup bizde olmayan mesaj.
    - `unknown` mesajın provider'daki durumu yalnızca not olarak gösterilir.
    - Yerel kayıt hiçbir durumda değiştirilmez: final durum final kalır (§18).
    - Sonuç `provider_reconciliations` tablosunda saklanır. 300 sn sonra yeniden sorulur, çünkü yolda kalmış bir
      çağrı geç varabilir; başarısız bir karşılaştırma 30 sn sonra yeniden denenir.
    - Karşılaştırmayı tetikleyenler: kampanyanın gönderim panosu (kendi kampanyası için) ve metrics isteği (her
      istekte en çok 2 kampanya).
  - **Pano.** Kampanyanın gönderim panosu kanal başına provider çağrılarını ve 429'ları, gönderilemeyenlerin
    nedenlerini ve provider karşılaştırmasını da gösterir. `/system` sayfası metrics ile hazır olma kontrolünü 5 sn'de
    bir gösterir.
  - **Sınırlar.** 60 sn, 3 hata, 300 sn, 30 sn ve hazır olma için 3 sn `config/delivery.php`'dedir.
- **Claude'un notu:**
  - Metrics ve gönderim panosu `GET` istekleri karşılaştırma için provider'a çağrı yapabilir. Yan etkisi, sonucu bir
    tabloya yazmaktır; istek başına sınırlıdır.
  - Listeleme mock provider'ın endpoint'idir. Gerçek bir provider'da bunun karşılığı bir rapor API'si ya da webhook
    olurdu.
  - Çağrı hızı, bizim çağrıyı başlattığımız ana göre ölçülür; provider'ın gördüğü varış anı değildir (§19 notu).
  - `provider_calls` temizlenmeden büyür; demo ölçeğinde sorun değil.
  - Metrics ve health de giriş istemez, öteki endpoint'ler gibi (§16). Portlar `127.0.0.1`'e bağlıdır.
  - **Gecikmenin nedeni** (izole yığında ölçüldü, 2026-12-03). Veritabanı container'ı durunca `db` adının çözümlenmesi
    her denemede yaklaşık 8 sn sürdü ve `/api/health` 32 sn sürdü. Laravel'in koduna göre kopan bağlantı hem
    bağlanırken hem sorguda bir kez daha denenir; 4 × 8 sn ölçülen süreyle uyuşuyor. PDO'nun `connect_timeout`'u ad çözümlemesini kapsamaz; bu yüzden ayrı süreç
    seçildi.
  - **Ayrı sürecin maliyeti ve açığı.** Her health isteği kısa bir PHP süreci başlatır (yaklaşık 25–50 ms).
    Veritabanı tam sürecin cevabıyla öteki sorgular arasında durursa, ana bağlantının kurulması bu sınırın dışında
    kalır.
  - **Metrics ve öteki endpoint'ler sınırsız.** Bu endpoint'lerin sunucu tarafında süre sınırı yok: veritabanı
    yokken `/api/metrics` 16–24 sn sonra 500 döndü. Ekran onu beklemez (§22).
- **Durum:** Uygulandı. Feature testler ve e2e ile doğrulandı (PLAN Aşama 12 kanıtı). Kullanıcının denemesinden sonraki
  üç düzeltme de testlerle doğrulandı; testler düzeltmeden önce kırmızıydı (2026-12-03). Kullanıcı ve bir başka agent
  yeniden denedi, geçti; aşama kapandı (2026-12-03). Yukarıdaki notlardaki sınırlamalar bilerek açık bırakıldı
  (kullanıcının kararı).

## 22. Arayüzün olgunlaştırılması (Aşama 13; Ö-28)

- **Karar (kullanıcı, 2026-12-03):** Yükleniyor, boş ekran ve ağ hatası durumları ile farklı ekran boyutları
  toparlanır. Arayüz daha şık ve profesyonel olur; kullanışlılık ön plandadır. Mevcut yapı üzerinden ilerlenir.
- **Dayanak:** Kullanıcının yukarıda belirtilen arayüz isteği.
- **Ek kararlar (Claude, Aşama 13).**
  - **Ortak görünüm.** Bütün ekranlarda aynı üst menü (yeni kampanya, sistem durumu) kullanılır. Kart, düğme, alan
    ve rozet sınıfları tek yerde tanımlıdır (`resources/css/app.css`). Yeni bağımlılık eklenmedi.
  - **Durumlar.** Yükleniyor, boş ve hata durumları her ekranda aynı bileşenle gösterilir (`StateMessage`); hata
    durumunda "Yeniden dene" düğmesi bulunur.
  - **Polling sırasında ağ hatası (TK-7).** Ekran bilinen son durumu göstermeye devam eder. Sorun belirtilir ve
    yeniden denenir; her başarısız denemeden sonra bekleme iki katına çıkar (pano en çok 15 sn, sistem sayfası en çok
    30 sn). "Şimdi dene" düğmesi bulunur. İlk başarılı yanıt ekranı günceller ve normal aralığa döndürür.
  - **Cevap gelmeyen istek de hatadır (kullanıcının denemesinden sonra, §21).**
    - Her polling isteğinin süre sınırı vardır: sağlık kontrolü 8 sn, metrics ve gönderim panosu 10 sn. Süresi dolan
      istek iptal edilir ve hata gibi gösterilir.
    - Sistem sayfası sağlık kontrolünü ve metrics'i ayrı ayrı sorar; biri yavaşsa öteki beklemez.
    - Güncel sağlık cevabı yoksa bant gri olur ve "Güncel duruma ulaşılamadı" der. Son bilinen durum yalnızca saatiyle
      yazı olarak gösterilir, renkli bant ya da kontrol kutuları olarak gösterilmez. Metrikler güncel değilse bu,
      saatiyle belirtilir.
  - **API hataları (TK-8).**
    - Framework'ün hataları (404, 405, 429, 5xx) Türkçe bir mesaj ve bir `code` ile döner. Laravel'in kendi mesajı
      yalnızca debug modunda `detail` olarak eklenir.
    - Kural doğrulamasının mesajları da Türkçedir (§15 notundaki İngilizce mesajlar).
    - Kendi cevabı olan reddetmeler (`CampaignRejected`) ve form doğrulama mesajları olduğu gibi kalır.
  - **Kampanya oluşturma.** Sahte servisin tanıdığı örnek brief'ler tek tıkla seçilebilir; brief karakter sayacı ve
    Ctrl + Enter kısayolu vardır. Üretim adımları (kitle, içerik, kaydedildi) gösterilir.
  - **Gönderim panosu.**
    - Kanal başına ilerleme çubuğu gösterilir.
    - Mesajlar filtrelenebilir: tümü, sorunlu, bekleyen, gönderildi.
    - Uzun metinler iki satıra kısaltılır ve istenince açılır.
  - **Ekran boyutları ve erişilebilirlik.**
    - Izgaralar dar ekranda tek sütuna iner; geniş tablolar yatay kayar.
    - Durum mesajlarında `role="status"` ya da `role="alert"`, ilerleme çubuğunda `progressbar`, filtrelerde
      `aria-pressed` kullanılır.
- **Claude'un notu:**
  - Ekran okuyucuyla ve gerçek mobil cihazda denenmedi. Görünüm, başsız Chromium'da 1280 ve 390 piksel
    genişlikte ekran görüntüsüyle kontrol edildi.
  - Karanlık tema yok.
- **Durum:** Uygulandı. e2e testleriyle doğrulandı; kullanıcı ve bir başka agent elle denedi, geçti. Aşama kapandı
  (2026-12-03, PLAN Aşama 13).
- **Yeniden tasarım (Aşama 16).**
  - **Karar (kullanıcı, 2026-12-04):** Arayüz güzelleştirilir. Seçilen yön: sol menülü panel.
  - **Gerekçe:** Arayüz "amatör ve kötü" görünüyordu (kullanıcı). Sol menü ana ekranlara ulaşmayı kolaylaştırır
    (kullanıcı).
  - **Ek kararlar (Claude).**
    - Geniş ekranda solda menü vardır: yeni kampanya, kampanyalar, sistem durumu. Dar ekranda menü üstte bir bara
      dönüşür. Yeni `/campaigns` sayfası bütün kampanyaları listeler (filtre: tümü, taslak, onaylandı).
    - Renkler `resources/css/app.css`'te tanımlıdır: koyu lacivert zemin ve metin, tek vurgu rengi (deniz yeşili
      `#0d7c74`), varyantlar için iki sabit renk (A mavi, B turuncu). Yazı tipi için aşağıdaki "Yazı tipi"
      maddesine bakın. İkonlar satır içi SVG'dir (`AppIcon`); yeni bağımlılık eklenmedi.
    - Önizleme, mesajın alıcıda göründüğü gibidir: SMS telefon ekranında bir balon, e-posta bir okuma paneli
      (`SmsPreview`, `EmailPreview`). Üretim ekranındaki taslaklar da aynı bileşenlerle gösterilir.
    - Kampanya ekranında içerik solda, önizleme ve onay sağdadır.
    - Takip ekranında üstte özet sayılar, sonra varyant kartları (A/B kampanyasında) ve kanal kartları vardır. Mesaj
      listesi her mesajı tek satırda gösterir; tıklanınca metnin tamamı açılır.
  - **Kampanyalar sayfası sayfalı (kullanıcı, 2026-12-04).** İlk halde liste en yeni 20 kampanyayı gösteriyordu ve
    filtre sayıları da bu 20 kayıttan sayılıyordu. Kullanıcının kararı: eski kampanyalara ulaşılabilmeli, sayılar
    doğru olmalı. Uygulama ayrıntıları (Claude):
    - `GET /api/campaigns?page=N&status=draft|approved` 20'şerlik sayfalar döndürür, en yenisi önce. `meta`, sayfa
      sayısını ve bütün kampanyalar için toplam, taslak ve onaylı sayılarını taşır; sayılar sayfadan değil, bütün
      kayıtlardan hesaplanır.
    - Geçersiz sayfa ya da durum 422 alır. Son sayfadan sonrası boş döner; ekran son sayfaya bir bağlantı gösterir.
    - Sayfa ve filtre adrestedir (`/campaigns?page=2&status=draft`): yenileme, paylaşılan bağlantı ve geri düğmesi
      aynı listeyi gösterir. Adresteki geçersiz bir değer ilk sayfa ve "Tümü" sayılır.
  - **Yazı tipi (kullanıcı, 2026-12-04).** Kullanıcı yazı tipinde Türkçe karakterlerin sorunlu göründüğünü buldu ve
    yazı tipinin değiştirilmesini istedi.
    - Neden (Claude, dosyada doğrulandı): ilk yazı tipi projede zaten olan Instrument Sans'tı ve yalnızca `latin`
      alt kümesiyle yükleniyordu. Bu dosyada ğ, İ, ş, Ğ, Ş yok; bu harfler sistemin başka bir yazı tipiyle
      çiziliyordu.
    - Yeni yazı tipi (Claude seçti): IBM Plex Sans, 400–700 ağırlıklarında, `latin` ve Türkçe
      harflerin bulunduğu `latin-ext` dosyalarıyla. Dosyalar lisansıyla (SIL OFL 1.1) `resources/fonts/`'tadır;
      `@font-face` kuralları `app.css`'tedir ve build onları pakete koyar. Build artık bir yazı tipi servisine
      bağlanmaz: önceki ayar yazı tipini build sırasında fonts.bunny.net'ten indiriyordu.
  - **Claude'un notu:**
    - Görünüm başsız Chromium'da 1280 ve 390 piksel genişlikte ekran görüntüleriyle kontrol edildi; gerçek mobil
      cihazda denenmedi.
    - Liste sayfa numarasıyla (offset) sayfalanır. Biri sayfalar arasında gezerken yeni bir kampanya üretilirse
      sayfaların sınırı bir kayıt kayar: bir kampanya iki sayfada görünebilir. Sayılar ile sayfa iki ayrı sorguyla
      okunur; ikisinin arasında üretilen bir kampanya o cevapta bir farka yol açabilir.
- **Çakışma kutusu ve son cila (Aşama 19).**
  - **Karar (kullanıcı, 2026-12-06):** İngilizce metin düzenlenirken kayıt çakışınca karşılaştırma kutusu Türkçe
    metni gösteriyordu. Kullanıcı bunu hata olarak bildirdi ve önce incelenmesini istedi. Ayrıca "daha kolay gezinti,
    daha kullanışlı ve tutarlı bir arayüz" için biraz cila istedi. Önerilen maddeler sorulunca seçimi Claude'a
    bıraktı ("Yine kendin incele biraz polishle").
  - **Dayanak:** Kullanıcının yukarıda belirtilen arayüz isteği.
  - **Hata (Claude, kodda doğrulandı):** Kutu, açık sekmeden bağımsız olarak her zaman A varyantının Türkçe SMS ve
    konusunu gösteriyordu. Artık açık sekmenin (varyant ve dil) güncel kaydedilmiş SMS, konu ve gövdesini, sekmenin
    adıyla ("B · İngilizce") gösteriyor. Yeni revizyonun hangi varyant, dil ve alanı değiştirdiğini de listeliyor;
    değişiklik başka bir sekmedeyse de görünür (`savedMessage`, `changedSinceBase`).
  - **Cila (Claude seçti):**
    - Dar ekranda üç menü öğesi eşit sekmelerdir (ikon üstte). 390 px'de "Sistem durumu" kesiliyordu.
    - Kampanya ekranında kaydet çubuğu, düzenleyici ekrandayken ekranın altında kalır. Dar ekranda kayıt durumu
      üstte, düğmeler altta durur.
    - Durum satırı, rozetteki "Taslak" ya da "Onaylandı"yı tekrar etmez.
    - Listelerde brief gerçekten iki satırla kısalır: `block` sınıfı `line-clamp`'i bozuyordu. Dar sütunda tarih ayrı
      satırdadır.
    - Kampanyalar sayfası diğer sayfalarla aynı genişliktedir.
    - Üretim sırasında henüz yazılmamış metinler boş balon yerine gri satırlarla gösterilir.
  - **Claude'un notu:**
    - Önerilip yapılmayanlar: kitle kartının daraltılması ve listeden gönderim panosuna doğrudan bağlantı. Liste
      satırının tamamı zaten bir bağlantı; ikinci bir bağlantı iç içe bağlantı olurdu. Onaylı kampanyanın ekranında
      "Gönderim panosu" düğmesi zaten var.
    - Çakışmada üstte kaydetmenin cevabı da (uyarı) görünüyor ve kutuyla aynı şeyi söylüyor. e2e testi bu uyarıya
      dayandığı için bırakıldı.
    - Görünüm başsız Chromium'da 1366 ve 390 px'de ekran görüntüleriyle kontrol edildi.

## 23. CI pipeline (Aşama 14; Ö-29, B-4)

- **Karar (kullanıcı, 2026-12-03):**
  - GitHub Actions'ta her push'ta ve pull request'te `make check` ve `make e2e` çalışır.
  - Gerçek API anahtarı gerektirmez.
  - Başarılı bir koşu ve bilerek bozulan bir testle başarısız olan bir koşu gösterilir.
- **Gerekçe:** CI şartnamede bonus olarak istenir (B-4). Playwright akışı da CI'da çalışır, çünkü kampanya üretme,
  düzenleme, onay ve gönderim akışının temiz bir ortamda da çalıştığı doğrulanmak istenir (kullanıcı, 2026-12-03).
- **Ek kararlar (Claude, Aşama 14).**
  - **Komutlar.** CI, geliştiricinin makinesindeki komutların aynısını çalıştırır (`make check`, `make e2e`).
    Her şey Docker'da çalışır; runner'a PHP ya da Node kurulmaz. Böylece CI'daki ortam yereldekinden ayrışmaz.
  - **Anahtarsız çalışma.** Claude, yığının parçası olan sahte servistir. `phpunit.xml` ve izole e2e yığını
    `ANTHROPIC_MODE=fake`'i zorlar (§20). İş akışı hiçbir secret kullanmaz; yetkisi yalnızca repoyu okumaktır.
  - **İşler.** `make check` ve `make e2e` iki ayrı, paralel iştir: biri kırmızı olduğunda öteki yine sonuç verir ve
    hangisinin kırıldığı PR'da ayrı görünür. Her iş için 30 dakikalık süre sınırı vardır. Aynı daldaki yeni bir push,
    hâlâ süren koşuyu iptal eder.
  - **Başarısız koşunun kayıtları.** Playwright izleri ile Laravel logları 7 gün artifact olarak saklanır.
- **Claude'un notu:**
  - Repo private olduğu için koşular hesabın GitHub Actions dakikalarından düşer. Yeşil koşuda `make check` 3 dk
    12 sn, `make e2e` 5 dk 11 sn sürdü. GitHub her işi yukarı yuvarlayarak saydığı için bir koşu yaklaşık 10 dakika
    tutar (PLAN Aşama 14 kanıtı).
  - İlk koşu, testlerin geliştirme makinesindeki derlenmiş ön yüze bağlı olduğunu gösterdi (iki sayfa testi). Temiz
    bir klonda çalışmak, yerelde görünmeyen bu tür bağımlılıkları yakalıyor.
  - Push her dalda çalıştığı için, aynı repodaki bir daldan açılan PR'da iş akışı iki kez koşar: biri push için, öteki
    PR'ın birleştirilmiş hali için.
  - `main` için branch protection (zorunlu kontroller) kurulmadı; istenmedi.
- **Durum:** Uygulandı, doğrulandı (2026-12-03): push sonrası yeşil koşu; bilerek bozulan testlerle push'ta ve pull
  request'te kırmızı koşu. Bağlantılar PLAN Aşama 14'te.

## 24. Zamanlanmış gönderim (Aşama 15; Ö-30, B-1)

- **Karar (kullanıcı, 2026-12-03):**
  - Onayda gönderim zamanı seçilir: hemen ya da ileri bir tarih ve saat.
  - Kullanıcı tarihi ve saati kendi saatine göre seçer; ekranda saat dilimi açıkça yazar. Sunucu zamanı UTC olarak
    saklar.
  - Seçilebilen aralık en az 1 dakika, en çok 30 gün ileridir. Geçmiş bir zaman reddedilir.
  - Zamanı gelmeden hiçbir mesaj gönderilmez. Yeniden başlatma planı kaybettirmez.
  - 60 dakikalık gönderim süresi planlanan saatte başlar; saatini bekleyen kampanya süresi geçmiş görünmez.
  - Mevcut onay, kitle ve izin kontrolleri korunur.
  - Planlanan gönderim saati gelmeden iptal edilebilir. Gönderim başladıktan sonra iptal bu aşamanın dışındadır.
- **Gerekçe:**
  - Zamanlanmış gönderim şartnamede bonus olarak istenir (B-1).
  - İptal: yanlış planlanan bir kampanyayı durdurabilmek faydalıdır (kullanıcı).
  - Saat dilimi: kullanıcı kendi saatine göre seçer ve hangi saate göre seçtiğini ekranda görür (kullanıcı).
  - En az 1 dakika: planlı gönderime küçük bir zaman payı bırakır (kullanıcı).
  - En çok 30 gün: demo için yeterlidir ve yanlışlıkla çok uzak bir tarih seçilmesini önler (kullanıcı).
- **Ek kararlar (Claude, Aşama 15).**
  - **Plan onayda kurulur.** Onay transaction'ı her şeyi planlı gönderimde de aynı şekilde yazar: onaylanan kitle,
    kişi ve kanal başına mesajlar, kuyruk işleri (§17). Fark yalnızca zamandadır:
    - Her mesajın `not_before` alanı gönderimin başladığı andır: hemen gönderimde onay anı, planlı gönderimde
      seçilen saat.
    - İşler database kuyruğuna o saate kadar gecikmeli girer (`available_at`).
    - Plan bütünüyle veritabanındadır. Ayrı bir zamanlayıcı süreci (cron, `schedule:run`) yoktur.
    - Metin ve kitle onay anında sabitlenir. İzin ve adres her çağrıdan hemen önce yeniden kontrol edilir; onaydan
      sonra uygun hale gelen kişi eklenmez (§17).
  - **Saatinden önce çağrı yok, iki katmanda.** Kuyruk işi saatine kadar tutar. `MessageSender` da `not_before`'dan
    önce çağrı yapmaz: erken çalışan bir iş (elle çalıştırılmış ya da gecikmesi kaybolmuş) çağrı yapmadan yeniden
    beklemeye döner.
  - **Süre.** 60 dakikalık gönderim süresi `not_before`'dan sayılır. `/api/metrics` ve `/api/health`'teki "süresi
    geçmiş mesaj" da aynı başlangıcı kullanır. Saatini bekleyen kampanyanın işleri kuyrukta "hazır" değil
    "gecikmeli" sayılır; bu yüzden kuyruk tıkanmış görünmez.
  - **Saat dilimi olmayan zaman reddedilir.** API gönderim zamanını yalnızca UTC farkı ya da `Z` içeren bir
    ISO 8601 değeri olarak kabul eder. Sunucu, zamanın kimin saatiyle okunduğunu tahmin etmez. Ekran seçilen anı UTC
    olarak gönderir.
  - **Ekran.**
    - Saat dilimi tarayıcıdan alınır.
    - Seçilen anın UTC farkı, o tarihe göre gösterilir (yaz saati bugünkünden farklı olabilir); UTC karşılığı da
      yazılır.
    - Yaz saatine geçilen gün var olmayan bir saat seçilirse saat ileri kayar ve ekran bunu söyler.
    - Takip ekranında yeni durumlar var: `scheduled` (saatini bekliyor) ve `cancelled`. Planlanan zaman,
      kullanıcının saatiyle ve saat dilimiyle gösterilir.
    - Ekran `scheduled` durumunda da izlemeyi sürdürür ve "Planı iptal et" düğmesini gösterir. Geç gelen bir
      "planlandı" yanıtı ekranı "gönderiliyor"dan geri götürmez.
  - **İptal.** `POST /api/campaigns/{id}/schedule-cancellation`.
    - Kampanya satırı kilitlenir (§16). Saat gelmemişse ve hiçbir mesaj denenmemişse bütün mesajlar "atlandı"
      (`schedule_cancelled`) olur ve kampanyaya iptal zamanı yazılır.
    - Hepsi ya da hiçbiri: denenmiş tek bir mesaj bile varsa iptal reddedilir (409 `sending_started`) ve hiçbir
      şey değişmez.
    - İptal ile o saatte çalışan bir worker aynı mesaj satırında yarışır. İptal önce gelirse worker'ın denemesi
      mesajı sonuçlanmış bulur ve çağrı yapmaz. Worker önce gelirse iptal reddedilir.
    - Cevabı kaybolan bir iptal yeniden istenebilir; aynı sonucu döner. Onay geçerli kalır, yalnızca gönderim
      iptal edilir.
- **Claude'un notu:**
  - İptal edilen kampanya yeniden planlanamaz; yeni bir kampanya üretmek gerekir.
  - İptal edilen planın işleri saatleri gelene kadar (en çok 30 gün) `jobs` tablosunda kalır ve metrics'te
    "gecikmeli" görünür. Saat gelince mesajlarını sonuçlanmış bulur ve çağrı yapmadan çıkarlar.
  - Saatini bekleyen kampanyanın takip ekranı açık kaldıkça 1,5 sn'de bir sorar, bekleme günler sürse de.
  - Saat dilimi tarayıcınınkidir. Cihazın saat dilimi yanlışsa plan o yanlış saate göre kurulur. Ekranda UTC
    karşılığı da yazdığı için fark görülebilir.
  - Planlanan saatin doğruluğu makinenin saatine bağlıdır: uygulama, worker'lar ve mock provider aynı makinenin
    saatini kullanır.
- **Durum:** Uygulandı, doğrulandı (2026-12-03; PLAN Aşama 15 kanıtı).

## 25. A/B varyantları (Aşama 16; Ö-31, B-2)

- **Karar (kullanıcı, 2026-12-04):**
  - Bir kampanyada iki farklı içerik olur (varyant A ve B). İkisi de düzenlenir, önizlenir ve birlikte onaylanır.
  - Kitle kişi bazında yaklaşık yarıya bölünür. Aynı kişi iki kanalda da aynı varyantı alır.
  - Bir kişinin varyantı yeniden denemede ya da yeniden başlatmadan sonra değişmez.
  - Sonuçlar varyant bazında gösterilir.
  - Mevcut normal gönderim, zamanlama ve iptal akışları korunur.
  - B varyantını üretimde Claude yazar. A/B seçilince Claude iki varyantı aynı üretimde yazar.
  - Varyant bazında gösterilen sonuçlar teslim sonuçlarıdır: kanal ve durum bazında sayılar. Açılma ya da tıklama
    verisi yoktur; kazanan ilan edilmez.
- **Gerekçe:**
  - A/B varyantları şartnamede bonus olarak istenir (B-2).
  - B'yi Claude yazar: iki alternatifi Claude hazırlar, kullanıcı ikisini de düzenleyip karşılaştırabilir
    (kullanıcı).
  - Teslim sonuçları gösterilir, çünkü açılma ve tıklama verisi yoktur (kullanıcı).
- **Ek kararlar (Claude, Aşama 16).**
  - **Veri.**
    - `campaigns.ab_test` üretimde belirlenir ve sonra değişmez.
    - Revizyonun mevcut metinleri A'dır. B, `b_sms_text`, `b_email_subject` ve `b_email_body` kolonlarındadır;
      veritabanı kısıtına göre üçü birden ya boştur ya doludur.
    - Her revizyon iki varyantı birlikte taşır. Düzenleme iki varyantı birlikte gönderir ve tek bir revizyon olur
      (§16).
  - **Bölme (`App\Delivery\VariantSplit`).**
    - Onaylanan kitlede bir kanaldan ulaşılabilir olan kişiler bölünür.
    - Kişiler kanallarına göre gruplanır: iki kanaldan ulaşılabilir olanlar, yalnızca e-posta, yalnızca SMS. Aşama
      17'den beri kanal grubunun içinde dile göre de (§26). Her grubun içinde sıra `sha256("kampanya id:kişi id")` ile
      belirlenir. A ve B sırayla dağıtılır; sayaç gruplar
      arasında devam eder.
    - Sonuç: iki varyanttaki kişi sayısı en çok 1 farklıdır, her kanaldaki sayı en çok 2.
    - Aynı kampanya ve aynı kitle her zaman aynı bölmeyi verir. Onaydan önce gösterilen bölme, kitle değişmediyse
      onaydakiyle aynıdır. Başka bir kampanyada aynı kişiler başka türlü bölünür.
    - Varyant onayda mesaj satırına yazılır (`messages.variant`) ve bir daha değişmez. Yeniden deneme ve yeniden
      başlatma aynı satırı, dolayısıyla aynı metni gönderir. Bir kişinin iki kanaldaki mesajı aynı varyanttandır.
  - **Kontroller.**
    - İki varyant da yalnızca kendi yarısına göre değil, bütün ulaşılabilir kitleye göre kontrol edilir
      (`DraftChecker`). Çünkü kitle onaya kadar değişebilir ve bölme ancak onayda kesinleşir.
    - Varyantlardan biri geçmezse kampanya onaylanmaz. B'nin hataları `b.sms.text` gibi alanlarda döner.
  - **Üretim.**
    - A/B istenince içerik çağrısı iki varyantı tek bir JSON'da (`{a, b}`) ister. Sistem prompt'u iki varyantın aynı
      teklif ve bilgilerle, ama denemeye değer biçimde farklı yazılmasını ister.
    - Akışta `delta` olayları `variant` taşır; `done` ayrıca `draft_b` ve `checks_b` taşır.
    - Varyantlardan biri geçersizse doğrulama hataları modele geri gönderilir. Kitle ve içerik aşamaları ortak
      toplam en fazla iki düzeltme hakkını kullanır (§15). Haklar tükendiğinde yanıt hâlâ geçersizse üretim
      `invalid_output` ile biter ve hiçbir şey kaydedilmez.
    - Tek içerikli üretim değişmedi.
  - **API.**
    - A eskisi gibi en üst düzeydedir. B, istekte ve cevapta `b` altındadır: `revision.b`, `checks_b`; önizlemede
      ayrıca `rendered_b` ve seçilen kişinin alacağı varyant (`recipient_variant`).
    - Kampanya ayrıntısı `split` taşır: varyant başına kişi, SMS ve e-posta sayısı.
    - Gönderim raporu `variants` (varyant başına kişi, durum ve kanal sayıları, onaylanan metinler) ve mesaj başına
      `variant` taşır.
    - A/B kampanyasında B'siz düzenleme ve tek içerikli kampanyada B gönderen düzenleme 422 alır.
  - **Ekran.**
    - Üretim ekranında "A/B testi" seçeneği vardır; iki varyant yan yana gösterilir.
    - Kampanya ekranında varyant sekmeleri ve bölme sayıları vardır. Önizleme seçilen kişinin hangi varyantı
      alacağını söyler ve o varyanta geçmek için bir düğme gösterir.
    - Takip ekranında varyant kartları, varyant filtresi ve her mesajda varyant işareti vardır.
- **Claude'un notu:**
  - Kanal bazındaki fark küçük kitlede belirgin olabilir. Referans veri setinde (3 ulaşılabilir kişi) A'ya 2 kişi
    (2 SMS, 1 e-posta), B'ye 1 kişi (0 SMS, 1 e-posta) düşer.
  - Mock provider açılma ve tıklama bildirmediği için hangi varyantın daha iyi olduğu ölçülemez. Ekran bunu söyler.
  - Varyant sayısı ikidir ve oran yarı yarıyadır; ayarlanamaz.
- **Durum:** Uygulandı, sahte Claude servisiyle doğrulandı (2026-12-04; PLAN Aşama 16 kanıtı). Gerçek Claude
  ile canlı değerlendirmede denendi (2026-12-05, §20; PLAN Aşama 18 kanıtı). A/B üç kez üretildi: ikisi kayıtlı
  kampanya oldu, biri yalnızca içerik çağrısıydı. Dört metin kümesi her seferinde tamamlandı, sınırlar içinde kaldı
  ve brief'teki oranı ve kodu taşıdı. Tarayıcıda onaylanan kampanyanın 11 mesajı provider'a kişinin varyantıyla
  ulaştı; B'nin düzenlenen İngilizce SMS'i düzenlenmiş haliyle gitti. Daha önce kullanıcının yaptırdığı bağımsız
  Codex incelemesi de (2026-12-04) A/B ve iki dili gerçek Claude ile denemişti; o Codex'in koşusudur, kanıtları bu
  repoda değil.

## 26. Kullanıcının diline göre içerik (Aşama 17; Ö-32, B-3)

- **Karar (kullanıcı, 2026-12-04):**
  - İlk desteklenen diller Türkçe ve İngilizcedir. Dili boş ya da desteklenmeyen alıcıya Türkçe gider.
  - Önizlemede seçilen kişiye hangi dilin gideceği görünür.
  - Onaylanan içerik sonradan değişmez.
  - A/B varyantları ve zamanlanmış gönderim korunur.
  - Testler mock ile yapılır; ücretli çağrı yapılmaz.
  - Claude her kampanyada iki dili de yazar (A/B'de dört metin).
  - Demo verisine yeni alıcılar eklenir: İngilizce konuşanlar ve dili boş ya da desteklenmeyenler. Mevcut 3.000 kişi
    değişmez.
  - Bölgeli dil kodları ana dile göre sayılır: `en-GB`, `en-US`, `EN` İngilizce, `tr-TR` Türkçe.
- **Gerekçe (kullanıcı, 2026-12-04):**
  - Kullanıcının diline göre içerik şartnamede bonus olarak istenir (B-3).
  - İki dil baştan hazırlanır: alıcının dili onaydan önce değişirse yeniden üretim gerekmez.
  - Demo verisine yeni alıcılar eklenir: dil desteği mevcut kişileri bozmadan gösterilebilir.
  - `en-US`, `en-GB` gibi kodlar ana dile göre yorumlanır: bu kişilere yanlışlıkla Türkçe gönderilmez.
  - Son üç seçim Claude'un sunduğu seçeneklerden seçildi; gerekçeleri kullanıcı sonradan verdi.
- **Ek kararlar (Claude, Aşama 17).**
  - **Dil.** `App\Enums\Language` (`tr`, `en`). `recipients.locale`'in yalnızca ana dili sayılır, büyük-küçük harf ve
    `-` / `_` fark etmez. Boş, tanınmayan ya da desteklenmeyen her değer Türkçedir. Kolon değişmedi (varsayılanı
    `tr`).
  - **İçerik.** Bir içerik (`App\Generation\Content`) iki dildeki metinlerdir: Türkçe en üstte, İngilizce `en`
    altında. Bu şekil her yerde aynıdır: Claude'un cevabı, revizyon, düzenleme, önizleme isteği. İngilizce metinler
    revizyonda `en_*`, B varyantınınki `b_en_*` kolonlarındadır.
  - **Kitle sürümü.** Üyelerde saklanan `locale` ve kişinin alacağı `language` vardır. Sürüme `language` girer
    (§16), `locale` girmez: aynı dilin iki yazılışı aynı mesajları verir. Varsayılan dil sürüme hiç yazılmaz; bu yüzden
    dil desteğinden önce hesaplanan sürümler (herkes Türkçe) değişmedi. Kitle farkında dil de bir alandır.
  - **Kontroller.** Her dil yalnızca o dili alacak kişilerle kontrol edilir (`DraftChecker`). Kimsenin almadığı dil
    de alıcı gerektirmeyen kontrollerden (boş metin, değişkenler, değersiz uzunluk) geçmelidir, çünkü kitle onaya
    kadar değişebilir. İngilizce hatalar `en.sms.text` gibi alanlarda döner.
  - **Gönderim.** Onayda her mesaj kişinin onaylanan kitledeki diliyle yazılır ve dil mesaja kaydedilir
    (`messages.language`). Onaydan sonra değişen `locale` hiçbir mesajı değiştirmez. Onaylanmış kampanyanın
    önizlemesi de onaylanan kitledeki dili kullanır.
  - **A/B.** Bölmede kişiler önce kanallarına, kanal grubunun içinde diline göre gruplanır (§25). Kişi ve kanal
    farkı eskisi gibi en çok 1 ve 2; dil içindeki fark en çok 3. Tek dilli kitlede bölme eskisiyle aynıdır.
  - **Üretim.** İçerik çağrısı iki dili tek JSON'da ister; prompt İngilizcenin kelimesi kelimesine çeviri değil,
    aynı teklifle doğal yazılmasını ister. `delta` olayları `language` taşır.
  - **API.** Kampanya ayrıntısında `audience.languages` (dil başına ulaşılabilir kişi ve varsayılan dili alan
    sayısı), `checks.en`; önizlemede `language` (dil, saklanan `locale`, varsayılan mı); gönderim raporunda mesaj
    başına `language`. `en` gönderilmeyen düzenleme 422 alır.
  - **Demo verisi.** `DemoRecipientSeeder` yalnızca ekler: `seed-en-00001` … `00300` (`en`, `en-GB`, `en-US`,
    `EN` sırayla) ve `seed-xx-00001` … `00030` (boş, `de`, `fr-FR`, `es`). İsimler kişinin diline uygun Faker
    dilinden gelir. İlk 3.000 kişinin üretimi değişmedi.
  - **Eski kayıtlar.** Dil desteğinden önceki revizyonların İngilizce metni yoktur; boş sayılır ve böyle bir taslak
    İngilizce metinleri yazılmadan onaylanmaz. Eski mesajların `language` değeri boştur (hepsi Türkçe yazılmıştı).
    Onaylanmış kampanyanın metinleri artık değişmediği için ekran onda düzeltilecek sorun göstermez; eski onaylı
    kampanyaların boş İngilizce metinleri de bu yüzden hata olarak görünmez.
  - **Ekran.** Üretim ve kampanya ekranlarında dil sekmeleri; kitle kartında dil sayıları; önizlemede kişinin
    alacağı dil, saklanan dili ve neden Türkçe aldığı; kişinin dili açık sekmeden farklıysa o dilin metnini açan
    düğme; takip ekranında her mesajda dil işareti.
- **Claude'un notu:**
  - İki dili her zaman yazmak, gerçek Claude'da içerik çağrısının çıktı token'ını yaklaşık iki katına çıkarır.
    İlk uygulama 4 Aralık'ta sahte servisle, sonraki canlı değerlendirme 5 Aralık'ta gerçek Claude ile
    doğrulandı; sonuçlar aşağıdaki durum satırındadır.
  - Dil sayısı sabittir. Yeni bir dil enum'a, revizyon kolonlarına, şemaya ve ekrana eklenmelidir.
- **Durum:** Uygulandı, sahte Claude servisiyle doğrulandı (2026-12-04; PLAN Aşama 17 kanıtı). Gerçek Claude ile
  canlı değerlendirmede denendi (2026-12-05, §20; PLAN Aşama 18 kanıtı). Yedi içerik üretiminin hepsinde Türkçe ve
  İngilizce metin tamamlandı; İngilizce yazılmış bir brief de vardı. Teslimde dili `en-GB`, `en-US` ve `en` olan kişiler
  İngilizce, Türkçe kişiler Türkçe metni aldı. Codex'in önceki koşusu da (2026-12-04) iki dili denemişti; kanıtları
  bu repoda değil.

## 27. Claude Code dosya koruması ve düzenleme sonrası kontrol (11 Aralık feedback)

- **Karar:** Kullanıcının onayladığı reviewer feedback'i doğrultusunda `.claude/settings.json` eklendi:
  `.env` için deny kuralları ve düzenlemeden sonra lint/test çalıştıran bir `PostToolUse` hook'u.
- **Uygulama tercihleri ve teknik gerekçeleri:**
  - `Read` ve `Edit` yasakları proje köküne sabitlenmiş kalıplarla `.env`, `.env.backup` ve `.env.production`
    dosyalarını alt klasörlerde de kapsar. `.env.example` açık kalır. `Write(path)` yerine `Edit(path)`
    kullanılır; Claude Code yazma araçlarının dosya izinlerini bu kuralla değerlendirir. Yeni genel bir
    `allow` izni verilmez; mevcut kişisel ayarlar değiştirilmez.
  - `Edit|Write` sonrasında yalnız ilgili kontrol grubu çalışır: PHP için Pint/PHPUnit, frontend ve mock
    için ESLint/Prettier/Vitest; ortak ayarlarda ikisi. Belge değişikliğinde uygulama testi çalışmaz.
    Değişen yol komut metnine eklenmez; komutlar sabittir ve Docker'a argüman dizisiyle verilir.
  - Hook Node 24 ile çalışır; uygulamanın Docker içindeki araçlarını kullanır. Host Node yalnız bu geliştirme
    entegrasyonunun ön koşuludur. Eksik bağımlılık veya imaj, başarılı kontrol gibi gösterilmez; otomatik
    paket kurulumu/indirme yapılmaz.
  - Geliştirme verisini ve cache'ini etkilememek için her çağrı kendine ait geçici DB/konteyner/ağ oluşturur.
    PHP kaynakları salt okunur; `.env` boş dosyayla, storage/cache tmpfs ile maskelenir. PHP testleri ayrı
    PostgreSQL'de test rolüyle çalışır; ağ internete kapalıdır. Node kontrollerinin ağı tamamen kapalıdır.
    Uygulamanın başlangıç script'i çağrılmaz; geliştirme migration/seed/servis işlemi yapılmaz.
  - **11 Aralık temiz kurulum düzeltmesi:** salt okunur kaynak altında Docker eksik alt mount dizinini
    oluşturamaz. Hook yalnız git dışındaki `node_modules/.vite-temp`, `.cache` ve `.vite` için eksik boş
    dizinleri hazırlar; gerçek cache yine tmpfs'tedir. Dizin yerine dosya veya symlink varsa durur; var olan
    dosyaları silmez/değiştirmez. Bağımsız `hook-clean.mjs` deneyi üç cache yokken ve ikinci çalıştırmada
    gerçek Docker ile iki kontrol grubunu sınar; kaynak ve sahte `.env` özetlerini karşılaştırır.
  - Script'in toplam kontrol bütçesi 240 sn, dış hook süresi 300 sn; aradaki pay temizlik içindir. Hata veya
    yakalanan sinyalde yalnız o çağrının kaynakları temizlenir. Temizlik hatası da bildirilir. SIGKILL veya
    erişilemeyen Docker için kalıntısız kapanış sözü verilmez.
- **Sınırlar:** İzin kuralları keyfi bir terminal programına karşı OS sandbox'ı değildir. `PostToolUse`
  düzenlemeden sonra çalışır; çıkış kodu 2 hatayı bildirir, düzenlemeyi geri almaz. Bash veya başka editörle
  yapılan değişikliklerde `Edit|Write` hook'u çalışmaz. Hook statik analizin, e2e'nin veya CI'ın yerine geçmez.
- **Doğrulama:** Yayınlanan JSON şeması geçerli. Kurulu Claude Code 2.1.337, internetsiz konteynerde yerel
  sahte API yanıtları ve sahte `.env` dosyalarıyla denendi: kök/alt klasör okuma-yazma engeli, backup/production
  okuma engeli, `.env.example` erişimi ve normal Edit/Write sonrası hook çalışması doğrulandı. Gerçek anahtar
  kullanılmadı. Hook'un gerçek izole koşusunda 364 PHPUnit / 6.091 assertion, 152 Vitest ve lint/biçim
  kontrolleri geçti. Sonraki temiz-cache regresyonunda iki gerçek hook koşusu da 385 PHPUnit / 6.148 assertion
  ve 160 Vitest ile geçti; kaynak ve sahte `.env` değişmedi. Ayrıntılı kayıt PLAN'dadır.
- **Kaynaklar:** [Claude Code izinleri](https://code.claude.com/docs/en/permissions#read-and-edit),
  [PostToolUse](https://code.claude.com/docs/en/hooks#posttooluse),
  [settings şeması](https://www.schemastore.org/claude-code-settings.json).
- **Durum:** Uygulandı ve yukarıdaki kapsamda doğrulandı; ücretli API, uygulama geçişi, commit veya push yapılmadı.

## Gerekçelerin kayıt durumu

§1, §2, §3, §8, §10 ve §11'in gerekçeleri 2026-12-04'te kullanıcıyla tamamlandı. §1'deki sorumlulukların
ayrılması, §5'teki NDJSON seçimi ve §13'teki kitle kurallarının kalan gerekçeleri 2026-12-11'de kullanıcıyla
netleştirildi; ilgili bölümlere yazıldı.

Kurulum ayrıntıları (§1 CORS, §4 ek kararlar, §6, §7 test veritabanı, §9), ilgili bölümlerde uygulama
seçimleri olarak kayıtlıdır. Kullanıcının kararları ve teknik uygulama notları ayrı belirtilir.
