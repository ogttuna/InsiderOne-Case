# Geliştirme planı

Proje küçük ve sıralı aşamalarla geliştirilir. Her aşama için amaç, kapsam, karara bağlanacak öneriler, tamamlanma
kanıtı ve ilgili kabul senaryoları yazılıdır. Kimlikler (`R-`, `T-`, `Ö-`, `B-`)
[REQUIREMENTS.md](REQUIREMENTS.md), senaryolar (`AK-`, `GN-` vb.) [ACCEPTANCE.md](ACCEPTANCE.md) dosyasındadır.

## Çalışma kuralları

1. **Kanıt olmadan tamamlandı yok.** Bir aşama ancak "Tamamlanma kanıtı" altındaki her madde gerçekten
   çalıştırılıp sonucu yazıldıktan sonra ✅ olur. Çalıştırılmamış bir test, deney ya da ölçüm çalıştırılmış gibi
   yazılmaz. Kısmen yapılan iş, neyin yapılmadığıyla birlikte açıkça not edilir.
2. **Kanıt kaydı.** Her kanıt, aşamanın altına tarih, komut ya da test adı ve kısa sonuçla işlenir.
3. **Önce karar, sonra kod.** Aşamanın başında, listelenen açık öneriler (`Ö-xx`) kullanıcıyla karara bağlanır ve
   [DECISIONS.md](../DECISIONS.md) dosyasına yazılır. Bu belge teknik ayrıntıları bilerek açık bırakır; onlar
   ilgili aşamada çözülür.
4. **Aşama sonu kontrolü.** Her aşamanın sonunda şunlar yapılır:
   - Kod değiştiyse `make check` yeşil olmalı. Yalnızca belgeler değiştiyse testler yeniden çalıştırılmaz.
   - İlgili ACCEPTANCE senaryolarının durumu güncellenir.
   - README'deki durum satırı güncellenir.
   - Claude, kullanıcıya oturumu `/export` ile dışa aktarıp `ai-sessions/` dizinine koymasını hatırlatır
     ([ai-sessions/README.md](../ai-sessions/README.md)).
5. **Kapsam disiplini.** Aşamanın kapsamı dışındaki işe başlanmaz. Plan değişirse önce bu belge güncellenir.

**Durum işaretleri:** ✅ tamamlandı (kanıtlı) · 🔄 devam ediyor ya da incelemede · ⬜ başlanmadı

## Genel bakış

| Aşama | Konu                                                                   | Bölüm                                  | Durum |
| ----- | ---------------------------------------------------------------------- | -------------------------------------- | ----- |
| 0     | Proje iskeleti                                                         | A · Temel                              | ✅    |
| 1     | Gereksinim, plan ve kabul belgeleri                                    | A · Temel                              | ✅    |
| 2     | Deney: atomik database queue                                           | B · Erken deneyler                     | ✅    |
| 3     | Deney: gerçek streaming                                                | B · Erken deneyler                     | ✅    |
| 4     | Veri modeli, seed ve referans veri seti                                | C · Mock LLM ile uçtan uca kampanya    | ✅    |
| 5     | Kitle: segment kuralı ve kişi sayısı                                   | C · Mock LLM ile uçtan uca kampanya    | ✅    |
| 6     | Mock LLM ile içerik üretimi ve doğrulama                               | C · Mock LLM ile uçtan uca kampanya    | ✅    |
| 7     | Önizleme, düzenleme ve onay                                            | C · Mock LLM ile uçtan uca kampanya    | ✅    |
| 8     | Gönderim, mock provider, canlı durum ve Playwright akışı               | C · Mock LLM ile uçtan uca kampanya    | ⬜    |
| 9     | Gerçek Claude entegrasyonu                                             | D · Gerçek Claude ve sağlamlaştırma    | ⬜    |
| 10    | Sağlamlaştırma: provider hataları ve retry                             | D · Gerçek Claude ve sağlamlaştırma    | ⬜    |
| 11    | Sağlamlaştırma: hız sınırı                                             | D · Gerçek Claude ve sağlamlaştırma    | ⬜    |
| 12    | Sağlamlaştırma: metrics ve health                                      | D · Gerçek Claude ve sağlamlaştırma    | ⬜    |
| 13    | Arayüzün olgunlaştırılması                                             | E · Arayüz                             | ⬜    |
| 14    | Bonus: CI pipeline (B-4)                                               | F · Bonuslar (zaman kalırsa)           | ⬜    |
| 15    | Bonus: zamanlanmış gönderim (B-1)                                      | F · Bonuslar (zaman kalırsa)           | ⬜    |
| 16    | Bonus: A/B varyantları (B-2)                                           | F · Bonuslar (zaman kalırsa)           | ⬜    |
| 17    | Bonus: kullanıcının diline göre içerik (B-3)                           | F · Bonuslar (zaman kalırsa)           | ⬜    |
| 18    | Teslim provası                                                         | G · Teslim                             | ⬜    |

Sıranın kimden geldiği ve gerekçesi [DECISIONS.md](../DECISIONS.md) §11'dedir.

---

## A · Temel

### Aşama 0 · Proje iskeleti ✅

**Amaç:** Seçilen stack'i, tek komutla çalışan ve kalite kapıları kurulu bir iskelet olarak hazırlamak.

**Kapsam:** Laravel 13 / PHP 8.4, PostgreSQL 18, database queue, aynı origin'den sunulan Vue 3 + TypeScript SPA,
Anthropic PHP SDK kurulumu ve yapılandırması, Docker Compose, Makefile, kalite araçları, README, DECISIONS ve
CLAUDE.md. Kampanya özelliği bu aşamada yoktur.

**Tamamlanma kanıtı** (tümü 2026-12-01'de çalıştırıldı):

- [x] `make check` yeşil: Pint, ESLint, Prettier, Larastan (level 8) ve vue-tsc hatasız; PHPUnit 7 test,
      15 assertion geçti.
- [x] Temiz klonda `docker compose up -d --wait app queue`: `app`, `queue` ve `db` sağlıklı. `/` 200 döndü,
      `/api/x` JSON 404 döndü. `.env`, `vendor/` ve `public/build` otomatik oluştu.
- [x] Temiz klonda `make test`: 7 test geçti.
- [x] `vite` servisi (`docker compose --profile dev up vite`): `public/hot` oluştu ve sayfa varlıkları
      `localhost:5173`'ten geldi. Servis durdurulunca `public/hot` silindi ve uygulama static build'e döndü.
- [x] `PHP_CLI_SERVER_WORKERS=4` ile konteynerde 4 worker süreci gözlendi.
- [x] Commit `2e9940c`, `origin/main`'e push edildi.

**Doğrulanmayanlar:**

- Temiz klonda düz, ön planda `docker compose up` denenmedi; onun yerine eşdeğeri olan `-d --wait` kullanıldı.
- UID'i 1000 olmayan Linux, macOS ve Windows ortamları denenmedi.
- Bir stream'in `artisan serve` üzerinden akması denenmedi (Aşama 3).

**Kabul senaryoları:** AL-1, AL-2, AL-3, AL-4, AL-5, AL-6 (✅)

### Aşama 1 · Gereksinim, plan ve kabul belgeleri ✅

**Amaç:** Şartnameyi izlenebilir maddelere ayırmak; verilmiş kararları ve açık önerileri ayrı tutmak; aşamaları
ve kabul senaryolarını yazmak.

**Kapsam:** `docs/REQUIREMENTS.md`, `docs/PLAN.md`, `docs/ACCEPTANCE.md` ve bunlarla tutarlı hale getirilmiş
README, DECISIONS, CLAUDE.md ve `ai-sessions/README.md`. Kod değişikliği yoktur.

**Tamamlanma kanıtı:**

- [x] Belgeler yazıldı ve kullanıcı geri bildirimleriyle iki kez güncellendi. Değişenler: plan sırası, mimari,
      kuyruk tekrar çalışma ilkesi, hız sınırının üst sınır olması, referans veri seti, Playwright akışı,
      bonuslar, DECISIONS'ta gerekçe ile Claude'un notunun ayrılması ve tekrarların azaltılması.
- [x] Belgeler arası bağlantılar ve kimlik tutarlılığı script ile kontrol edildi (2026-12-01): kırık bağlantı yok;
      her `R`, `B`, `T`, `U` ve `Ö` kimliği tanımlı; 81 senaryonun aşamaları bu plandaki listelerle aynı; her öneri
      bir aşamaya bağlı.
- [x] Kullanıcı belgeleri inceledi ve onayladı (2026-12-01).
- [x] Belgeler commit edilip `origin/main`'e push edildi (2026-12-01).

**Kabul senaryoları:** yok (bu bir belge aşaması)

---

## B · Erken deneyler

İki küçük deney. Amaç kalıcı özellik kodu yazmak değil, iki varsayımı sınamaktır. Deney kodu ya kalıcı bir teste
ya da tekrar çalıştırılabilir bir deney script'ine (`tests/Experiments/`) dönüşür ya da silinir; sonuçlar
DECISIONS.md'ye yazılır.

### Aşama 2 · Deney: atomik database queue ✅

**Amaç:** Bir uygulama kaydı ile ona ait kuyruk işinin birlikte oluştuğunu ya da hiçbirinin oluşmadığını
göstermek. Ayrıca bir işin tekrar çalışabildiğini gözlemek; bu tekrar çalışma, gönderim kodunun buna dayanıklı
yazılmasını gerektirir (T-15).

**Kapsam:**

- Dahil:
  - Uygulama kaydı ve job kaydı **aynı açık PostgreSQL bağlantısı üzerinden, aynı transaction içinde** yazılır.
    Kuyruğun uygulamadan ayrı bir veritabanı bağlantısı kullanmadığı gösterilir.
  - Transaction geri alınınca ikisinin de oluşmadığı, tamamlanınca ikisinin de oluştuğu gösterilir.
  - İşin ortasında öldürülen bir worker'ın işinin daha sonra yeniden çalıştığı gözlenir.
- Hariç: gerçek gönderim, provider, kalıcı veri modeli ve kapasite ölçümü.

**Karara bağlanacaklar:** Yok. Deney T-04 ve T-15'i sınar; T-04 yetersiz çıkarsa alternatif konuşulur.

**Tamamlanma kanıtı:**

- [x] Ön koşul: testler geliştirme veritabanına dokunamıyor (2026-12-01). Üç katman var: test rolü geliştirme
      veritabanına bağlanamıyor (`TestDatabaseTest`), `phpunit.xml` test veritabanını ve rolünü zorluyor,
      `TestCase` adı `_test` ile bitmeyen bir veritabanında testi başlatmıyor. Bu son katman, geliştirme config'i
      cache'liyken `artisan test` çalıştırılarak denendi: 5 testin hepsi
      `Refusing to run tests against database [campaign_composer]` hatasıyla durdu.
- [x] Feature test `QueueAtomicityTest` (2026-12-01):
      - Kuyruk, uygulamayla aynı bağlantı nesnesini kullanıyor. Gözlemci, PID'i farklı ayrı bir PostgreSQL oturumu.
      - Transaction açıkken gözlemci ne kaydı ne de job'u görüyor; commit'te ikisini birlikte görüyor; rollback'te
        hiçbiri kalmıyor.
      - `make test`: 11 test, 33 assertion geçti; temiz bir veritabanı volume'unda da geçti.
      - Negatif kontrol: kuyruk ayrı bir bağlantıya yönlendirilince (`DB_QUEUE_CONNECTION=observer`) üç test de
        başarısız oldu.
- [x] Tekrar çalışma deneyi `tests/Experiments/worker-crash.sh [tries]` (2026-12-01). Deney test veritabanında,
      ayrı bir kuyrukta çalışıyor: iş başlayınca kaydını tutuyor ve 4 sn bekliyor. Bu sırada worker konteyneri
      `docker kill --signal=KILL` ile öldürülüyor (çıkış kodu 137, yeniden başlatma yok) ve ikinci bir worker
      başlatılıyor (`retry_after` = 6 sn).
      - `tries=3`: İş `attempts=1` ve rezerve durumda kaldı. Worker 2 aynı işi 6,1 sn sonra 2. deneme olarak aldı
        ve bitirdi. Kuyrukta ve `failed_jobs`'ta satır kalmadı. Kontroller geçti.
      - `tries=1` (`queue:work` varsayılanı ve şu anki `queue` servisi): Worker 2 işi 6 sn sonra aldı, ama
        çalıştırmadan `MaxAttemptsExceededException` ile `failed_jobs`'a attı. Kontroller geçti.
- [x] Deney script'i PHPUnit dışında çalıştığı için kendi korumasını uyguluyor (2026-12-01). Veritabanı ayarları
      açıkça veriliyor ve cache'lenmiş config yok sayılıyor. Laravel ile `psql` (TCP üzerinden, parolayla) gerçekte
      bağlandıkları veritabanını ve rolü raporluyor. Biri `_test` değilse ya da rol superuser ise script ilk
      yazmadan önce duruyor. Deneme için test veritabanına önceki bir çalıştırmadan kalmış artıklar ve aynı adlı
      eski bir konteyner bırakıldı:
      - Hedef geliştirme veritabanı, geliştirme superuser'ı ya da yanlış parola: üç durumda da script
        `REFUSED ... Nothing was changed` ile durdu. İki veritabanının tablo ve satır sayıları ile konteynerler
        önceki halleriyle birebir aynı kaldı.
      - Geliştirme config'i cache'liyken: Script test veritabanını hedefledi, artıkları temizledi ve kontroller
        geçti. Geliştirme veritabanı değişmedi.
      - Ardından `tries=1` ve `tries=3` temiz durumda yeniden çalıştırıldı; ikisi de yukarıdaki sonuçları verdi.
- [x] Sonuçlar DECISIONS.md §3'e yazıldı.

**Kabul senaryoları:** GN-1, GN-2, GN-9

### Aşama 3 · Deney: gerçek streaming ✅

**Amaç:** Claude'un ürettiği yanıtın ekrana gerçekten parça parça ulaştığını göstermek. Arada hiçbir katman (SDK,
PHP, web sunucusu) içeriği tamponlamamalıdır. Gerçek API'ye para harcanmaz. Yanıtı, gerçek API'nin olay biçimini
üreten yerel bir sahte Claude servisi verir ve yanıt resmî SDK'dan geçer (DECISIONS §5). Gerçek Claude Aşama 9'dadır.

**Kapsam:**

- Dahil:
  - Sahte Claude servisi → resmî SDK → Laravel streamed response (NDJSON) → `artisan serve` → `fetch` +
    `ReadableStream` → deney sayfası (`/experiments/stream`).
  - Stream açıkken diğer isteklerin yanıt verip vermediği.
  - Bağlantı koptuğunda ekranın "tamamlandı" değil, hata göstermesi.
  - İstemci iptal edince sunucunun üretimi bırakıp bırakmadığı.
- Hariç: kampanya modeli ve kalıcı kayıt. Deney endpoint'i ve sayfası, yerine gerçek akış gelince (Aşama 6)
  kaldırılır.

**Karara bağlanacaklar:** Ö-03, Ö-19 (ikisi de karara bağlandı; DECISIONS §5 ve §6)

**Tamamlanma kanıtı** (tümü 2026-12-01'de, uygulamanın adresi `http://localhost:8000` üzerinden çalıştırıldı):

- [x] `curl -N` ile NDJSON satırları: ilk satır 212 ms'de, sonrakiler ~120 ms arayla geldi, `done` 2862 ms'de.
      Yanıt başlıkları `Connection: close` ve uzunluk ya da chunked bilgisi yok. Yani HTTP düzeyinde normal bitiş ile
      kopma ayırt edilemiyor; tamamlandığını yalnızca `done` satırı gösteriyor.
- [x] Gerçek tarayıcıda (headless Chrome 157, `node tests/Experiments/stream-browser-check.mjs normal`; betik deney
      sayfasıyla birlikte Aşama 6'da kaldırıldı) ilk metin 137 ms'de ekranda göründü. Metin her ~120 ms'de büyüdü
      ve 2781 ms'de "Tamamlandı" yazdı.
- [x] Stream sürerken aynı tarayıcıdan atılan `/up` 6 ms'de, `/` 19 ms'de yanıt verdi. Sunucunun eşzamanlı sınırı:
      4 stream açıkken `/up` ~5 ms'de yanıt verdi; 5 stream açıkken bir stream bitene kadar (~2,4 sn) bekledi.
      Ana süreç de istek karşıladığı için kapasite 4 değil 5 istek.
- [x] Sahte servis bağlantıyı 23 parçanın 11.'sinde koparınca (`drop`) SDK hata fırlattı ("Response body ended
      before the chunked body was complete"). Ekranda `Hata — … yanıt tamamlanmadı` göründü, "Tamamlandı" hiç
      görünmedi.
- [x] Uygulama sunucusu stream ortasında yeniden başlatılınca (`server-restart`) tarayıcı bağlantının temiz
      kapandığını gördü. Ekran yine de `done` gelmediği için `Hata — Bağlantı yanıt tamamlanmadan kapandı` gösterdi.
- [x] İptal (`cancel`): Ekran "İptal edildi" gösterdi. Sahte servisin logu, uygulamanın Claude tarafındaki
      bağlantıyı 23 parçanın 9.'unda, iptalden yaklaşık 0,5 sn sonra kapattığını gösterdi.
- [x] Feature test `StreamExperimentTest`: SDK'nın HTTP katmanında sahte SSE yanıtıyla, ağsız. Normal yanıt
      `delta…done` üretiyor; `message_stop` gelmeden biten yanıt ve bağlantı hatası `error` ile bitiyor; senaryo
      doğrulanıyor. `make check` yeşil (15 test).
- [x] Protokol ve web sunucusu kararları DECISIONS.md §5 ve §6'ya yazıldı.

**Kabul senaryoları:** AK-2, AI-9, AI-10

---

## C · Mock LLM ile uçtan uca kampanya

Bu bölümün sonunda örnek brief, tarayıcıdan başlayıp ayrı mock provider servisine kadar mutlu yolda çalışır.
İçeriği mock LLM üretir. Gerçek Claude (Aşama 9), provider hataları, retry ve hız sınırı (Aşama 10–11) bu bölüme
dahil değildir. Bu yüzden bölüm bitince R-10 ve R-12 henüz karşılanmış olmaz.

### Aşama 4 · Veri modeli, seed ve referans veri seti ✅

**Amaç:** Kitle sorguları ve gönderim için gereken alıcı verisini kurmak. Birkaç bin sahte kullanıcı ve
ACCEPTANCE'taki 6 kişilik referans veri seti hazırlanır.

**Kapsam:**

- Dahil:
  - Alıcı verisi: ad, e-posta, telefon, şehir, kanal izinleri ve alışveriş geçmişi (örnek brief'teki "sepete
    ekleme" ve "alışveriş" olaylarını ifade edebilecek biçimde).
  - `docker compose up` sırasında çalışan ve yalnızca eksikleri ekleyen seed.
  - Saklanan demo referans tarihi (DECISIONS §12).
  - Testlerde kullanılacak referans veri seti (K1–K6).
- Hariç: kampanya ve gönderim tabloları (Aşama 7–8). Factory eklenmedi; testler seeder'ları kullanıyor, gerekirse
  Aşama 5'te eklenir.

**Karara bağlanacaklar:** Ö-25 (karara bağlandı; DECISIONS §12)

**Tamamlanma kanıtı** (2026-12-01):

- [x] `docker compose up` (`make up`): migration'lar çalıştı ve seed 553 ms'de 3.000 alıcı ekledi (6.402 olay,
      referans tarihi 2026-12-01). Sıfırdan oluşturulan bir veritabanında da (ayrı compose projesi) yığın 6 sn'de
      hazır oldu ve 3.000 alıcı yüklendi.
- [x] İkinci `up`: `make down && make up` sonrasında seed "0 added, 3000 already present" dedi. Öncesinde
      `seed-00001`'in SMS izni elle kapatılmıştı. Yeniden başlatmadan sonra izin kapalı kaldı; alıcı ve olay
      sayıları ile bütün satırların özeti (md5) birebir aynı çıktı. İzin sonra seed değerine geri alındı.
- [x] Aynı durum testte, seed farklı bir günde (2027-01-15) yeniden çalıştırılarak da gösterildi: izin kapalı kaldı,
      hiçbir satır değişmedi, referans tarihi 2026-12-01'de kaldı. Silinen bir alıcı (`seed-00042`) aynı bilgilerle
      ve aynı olaylarla geri eklendi (`DemoRecipientSeederTest`).
- [x] Örnek brief, geliştirme verisinde referans tarihine göre 258 kişi buluyor: 244'ü ulaşılabilir, 171'i SMS'le,
      204'ü e-postayla. Sorgu bu aşamada geçici bir SQL'di; Aşama 5'te yerini kitle motoru aldı ve aynı sonucu verdi.
- [x] Referans veri seti ACCEPTANCE'taki tabloyla birebir aynı: 4 eşleşen, 3 ulaşılabilir, 2 SMS, 2 e-posta
      (`ReferenceAudienceTest`). Tekrar çalıştırınca bir şey eklenmiyor.
- [x] Mock adresler: Bütün telefonlar `+999`, bütün e-postalar `@example.com` ile bitiyor; testle gösterildi.
- [x] `make check` yeşil (21 test). Aşama 2'nin worker çökmesi deneyi yeni başlatma düzeninde yeniden çalıştırıldı;
      kontrolleri geçti ve hiçbir veritabanına seed yazmadı.

**Kabul senaryoları:** KT-8, IS-5, IS-9

### Aşama 5 · Kitle: segment kuralı ve kişi sayısı ✅

**Amaç:** Kural formatını, doğrulamayı, güvenli sorgu üretimini ve kanal bazında ulaşılabilir alıcı sayımını
LLM'den bağımsız olarak kurmak.

**Kapsam:**

- Dahil: kural şeması, doğrulama, kuralı sorguya çevirme, izin ve adres filtresi, kişi sayısı endpoint'i (T-10).
  Zaman pencereleri demo referans tarihine göre hesaplanır (DECISIONS §12).
- Hariç: içerik üretimi (Aşama 6) ve arayüz.

**Karara bağlanacaklar:** Ö-01 (karara bağlandı; DECISIONS §13)

**Tamamlanma kanıtı** (2026-12-01):

- [x] Kural doğrulama (`SegmentRuleTest`): Örnek brief'in kuralı kabul ediliyor. 17 geçersiz ya da desteklenmeyen
      durumun her biri, geçerli bir koşulun yanında bile kuralın tamamını reddediyor; yani hiçbir koşul atlanmıyor.
      Boş kural ve boş koşul listesi de reddediliyor. Desteklenmeyen anahtarlar hata mesajında adıyla geçiyor.
- [x] Sayım (`AudienceCounterTest`): Şehir, olay ve gün sayısı değişebiliyor (Ankara; son 7 ve 2 günde alışveriş;
      son 5 ve 4 günde sepete ekleme). Pencerenin başı dahil, sonu hariç. Aynı pencerede üç olayı olan kişi bir kez
      sayılıyor. "Olmadı" tarafında (`NOT EXISTS`) sınırlar aynı biçimde çalışıyor.
- [x] Testin hata yakalayabildiği denendi: Pencere sonu dahil edilince sonuç 4, başı hariç tutulunca 2 çıktı
      (beklenen 3) ve test iki durumda da başarısız oldu.
- [x] Parametreli sorgu: Kural değerleri SQL metninde değil, yalnızca bağlı parametrelerde. Tırnak içeren bir şehir
      adı (`İstanbul' OR '1'='1`) yalnızca o şehirdeki tek kişiyle eşleşti. Kod incelemesi: koşullar yalnızca query
      builder'ın bağlı parametrelerini kullanıyor; `selectRaw` içindeki SQL sabit.
- [x] Endpoint (`AudienceCountEndpointTest`): Referans veri setinde 4, 3, 2, 2 ve `reference_date: 2026-12-01`;
      geçersiz kural 422.
- [x] Boş adres: Telefonu ya da e-postası boş veya yalnızca boşluk olan kişi o kanaldan sayılmıyor, diğer kanalı
      doluysa orada sayılıyor. Testi önce düzeltme yapılmadan çalıştırdım: 3 / 2 / 1 / 1 beklenirken 3 / 3 / 3 / 3
      döndü, yani sayım boş adresleri "var" kabul ediyordu. Düzeltmeden sonra test geçti. Demo verisinde boş adres
      olmadığı için canlı sonuç değişmedi (258 / 244 / 171 / 204).
- [x] Uygulamanın adresinden (`localhost:8000`), 3.000 kişilik demo verisinde:
      - Örnek brief 258 / 244 / 171 / 204 döndürdü. Bu, Aşama 4'teki bağımsız SQL'in sonucuyla aynı.
      - Ankara ve 14 gün 78 / 72 / 55 / 60; son 7 günde alışveriş yapanlar 164 / 156 / 107 / 130.
      - Geçersiz kurallar 422 ve hatanın yeriyle döndü. Yanıt süreleri 30–55 ms.
- [x] `make check` yeşil (49 test).

Kabul senaryolarından AK-1, AI-3, AI-4, KT-1, KT-4, KT-7 ve KT-9'un bu aşamadaki kısmı doğrulandı. Hepsinin bir
kısmı sonraki aşamalara bağlı olduğu için ACCEPTANCE'ta henüz ✅ değiller.

**Kabul senaryoları:** AK-1, AI-3, AI-4, KT-1, KT-4, KT-7, KT-9

### Aşama 6 · Mock LLM ile içerik üretimi ve doğrulama ✅

**Amaç:** Brief'ten segment kuralını, SMS'i ve e-postayı mock LLM ile stream ederek üretmek ve çıktıyı backend'de
doğrulamak. Uygulama bu aşamadan itibaren geliştirme sırasında mock LLM ile uçtan uca çalışabilir.

**Kapsam:**

- Dahil:
  - Mock LLM ve onun bağlandığı yer.
  - Yapılandırılmış çıktının JSON şeması.
  - Stream endpoint'i (Aşama 3'te seçilen protokolle).
  - İçerik doğrulama: 160 / 80 karakter limitleri ve kişiselleştirme değişkenleri.
  - Şemaya uymayan, limit aşan ve yarıda kesilen çıktıların ele alınması.
  - Desteklenmeyen istek (DECISIONS §14): Koşullar değiştirilip devam edilmez. Neyin desteklenmediği anlaşılır bir
    hatayla gösterilir ve kullanıcı brief'ini düzenleyip yeniden gönderir. Yeni bir soru-cevap akışı kurulmaz.
  - Minimal arayüz: brief formu, akan içerik, kural ve kişi sayısı.
  - Aşama 3'ün deney endpoint'inin ve sayfasının kaldırılması.
- Hariç: gerçek Claude ve onun hata türleri (Aşama 9), kampanyanın kalıcı kaydı (Aşama 7).

**Karara bağlanacaklar:** Ö-02 (şema), Ö-04 (geçersiz çıktı), Ö-05, Ö-06, Ö-07 (desteklenmeyen isteğin nasıl
bildirileceği), Ö-24, Ö-26, Ö-27 (karara bağlandı; DECISIONS §15)

**Tamamlanma kanıtı** (2026-12-02):

- [x] Mock LLM ile feature testler (`GenerationEndpointTest`, SDK'nın HTTP katmanında hazır yanıtlarla, referans veri
      setinde):
      - Geçerli yanıt: önce `audience` (4 / 3 / 2 / 2 ve kuralın okunur açıklaması), sonra `delta`'lar, sonunda `done`.
        Akan parçaların birleşimi son taslakla birebir aynı. Değerler yerleşince en uzun SMS 60, en uzun konu 29.
      - Desteklenmeyen istek: tek bir `error` (`unsupported`), istek ve nedeniyle. Kitle ve taslak yok; modele
        yalnızca bir çağrı gidiyor, içerik çağrısı yapılmıyor.
      - Geçersiz kitle yanıtı (desteklenmeyen koşul, `unsupported` ile birlikte gelen kural, JSON olmayan yanıt):
        `invalid_output`, içerik çağrısı yok.
      - Geçersiz taslak (bozuk JSON, eksik alan, yanlış tip, tanımsız değişken, 160 / 80 aşımı): `invalid_output`,
        hiçbir zaman `done` yok. SMS aşımı iki alıcıdan yalnızca birinde (160 ve 161); "1 / 2 alıcıda" raporlanıyor.
      - Boş değer: bir alıcının adı boşken `done` geliyor; eksik alan kanal ve kişi sayısıyla raporlanıyor, taslağa
        yedek metin girmiyor.
      - Kesik stream ve `max_tokens`: metin akmış olsa da `incomplete` ile bitiyor. Ulaşılamayan model:
        `unavailable`.
- [x] Birim testleri: karakter sayımı (12 ortak örnek), değişkenler, akan JSON okuyucu (kaçış dizisinin ya da
      emojinin ortasından dahil, her olası iki parçaya bölmede ve tek tek karakterle son değerler birebir aynı).
      Vitest: aynı 12 örnek tarayıcı tarafında; `done` gelmeden biten akış başarısız; eski üretimin iptal hatası ve
      geç gelen olayları yeni üretimi bozmuyor.
- [x] Testlerin hatayı yakaladığı denendi: Sayım `grapheme_strlen` yerine `mb_strlen` ile yapılınca 6 test
      başarısız oldu (5 ortak örnek ve SMS sınırı). Composable'da eski üretimin durumu yazmasını engelleyen koruma
      kaldırılınca "abort hatası" testi, eski üretimin olaylarını süzen koruma kaldırılınca "geç gelen olay" testi
      başarısız oldu.
- [x] `make check` yeşil: 79 PHPUnit testi (key yok; testlerde sahte servisin adresi çözülemeyen bir host) ve 16
      Vitest testi; Pint, ESLint, Prettier, Larastan ve vue-tsc temiz.
- [x] Canlı uygulama (`localhost:8000`, 3.000 kişilik demo verisi, sahte Claude servisi):
      - Örnek brief: kitle 580 ms'de (258 / 244 / 171 / 204, Aşama 5 ile aynı), ilk metin 1.250 ms'de, `done`
        4.504 ms'de. Ankara 78 / 72 / 55 / 60 ve son 7 gün 164 / 156 / 107 / 130 de tamamlandı.
      - Yaş isteği ve tanınmayan brief `unsupported`; `#invalid-rule` `invalid_output`. Üçünde de sahte servisin
        logunda yalnızca kitle çağrısı var, taslak çağrısı yok.
      - `#invalid-draft`, `#unknown-variable` ve `#too-long` (171 alıcının 7'sinde 162 karaktere çıkıyor)
        `invalid_output`; `#max-tokens` ve `#drop` `incomplete` ile bitti.
- [x] Tarayıcıda (headless Chrome 157, `node tests/Browser/generation-check.mjs`), 14 kontrolün hepsi geçti:
      - Örnek brief: kitle 466 ms'de, ilk SMS metni 1.134 ms'de, "Tamamlandı" 4.389 ms'de. Kitle taslaklardan önce
        geliyor ve sayılar endpoint ile aynı.
      - Yaş isteği: hata isteği adıyla gösteriyor; kitle ve taslak hiç görünmüyor.
      - Kesik stream: yarım metin görünür kalıyor ama "kullanılamaz" diye işaretleniyor; "Tamamlandı" hiç
        görünmüyor.
      - Birinci üretim akarken ikinci başlatılınca yalnızca ikincinin sonucu görünüyor; ikinci tıklamadan sonra
        birincisinden hiçbir şey ve "İptal edildi" görünmüyor. Sahte servisin logu birinci üretimin bağlantısının
        65 parçanın 16.'sında kapandığını gösterdi.
      - İptal ve akış sırasında sayfa yenileme: yarım taslak geçerli görünmüyor; yenilemeden sonra ekran boş.
      - Chrome 12 ortak örneğin hepsini backend ile aynı sayıyor.
- [x] Eksik değer ekranda: Geliştirme veritabanında bir alıcının adı geçici olarak boşaltıldı. Üretim tamamlandı ve
      "SMS: 1 alıcıda {{first_name}} boş; mesajda boş kalacak." (e-posta için de) göründü. Ad sonra geri yüklendi.
- [x] Aşama 3'ün deney endpoint'i, sayfası, testi ve tarayıcı betiği kaldırıldı. Kararlar DECISIONS §15'te.

Kabul senaryolarından AK-1, AK-2, AI-1, AI-8, AI-15, KT-5, ON-8 ve TK-8'in bu aşamadaki kısmı doğrulandı. Kalan
kısımları sonraki aşamalara bağlı olduğu için ACCEPTANCE'ta henüz ✅ değiller.

**Kabul senaryoları:** AK-1, AK-2, AI-1, AI-2, AI-3, AI-5, AI-6, AI-8, AI-9, AI-15, KT-5, ON-8, TK-3, TK-8

### Aşama 7 · Önizleme, düzenleme ve onay ✅

**Amaç:** Üretilen taslağı kampanya olarak kaydetmek, düzenletmek ve belirli bir revizyonu onaylatmak.

**Kapsam:**

- Dahil: kampanya ve revizyon kaydı; oluşturma, düzenleme ve onay endpoint'leri; sunucu tarafı doğrulama; eski
  revizyonla ve iki kez onaya karşı koruma; kişiselleştirilmiş önizleme; önizleme, düzenleme ve onay için minimal
  arayüz. Kullanıcının bu aşamada eklediği: erişimin localhost'la sınırlanması ve başka sitelerden gelen kayıt ve
  onay isteklerinin reddedilmesi; onayın incelenen kitle haline bağlanması ve onaylanan kitlenin saklanması
  (DECISIONS §16).
- Hariç: gönderim. Gönderim işlerinin onayla birlikte oluşturulması Aşama 8'de eklenir.

**Karara bağlanacaklar:** Ö-06 (önizleme), Ö-08, Ö-09 (Aşama 8'den öne alındı), Ö-18, Ö-20, Ö-28 (karakter
sayaçları) (karara bağlandı; DECISIONS §16)

**Tamamlanma kanıtı** (2026-12-02):

- [x] Feature testler (`CampaignReviewTest`, referans veri setinde):
      - Düzenleme: geçerli düzenleme 2. revizyon olur, 1. revizyon değişmez; metin NFC'ye çevrilerek saklanır.
        Değişmeyen metin yeni revizyon oluşturmaz.
      - Düzenleme doğrulaması: SMS iki alıcıdan birinde 161 karakter ("1 / 2 alıcıda"), konu 81, tanımsız
        değişken, boş metin, eksik alan. Hepsi alan bazında 422; yeni revizyon yok.
      - Eski revizyon üzerinde kayıt 409 (`stale_revision`) ve yanıtta güncel revizyon. Eski revizyonla onay 409,
        kampanya taslak kalıyor.
      - Onay yalnızca bir kez: ikinci istek 409 (`already_approved`), onay zamanı değişmiyor. Onaydan sonra
        düzenleme 409.
      - Boş kitle (kimse eşleşmiyor) ve izinlerin hepsi geri çekilmiş kitle onaylanamıyor (422
        `no_reachable_recipients`). Kayıttan sonra veri değişip SMS 168 karaktere çıkınca onay 422
        (`invalid_draft`).
      - Önizleme: kaydedilmemiş metin seçilen kişinin değerleriyle dolduruluyor ("Selam Mehmet Demir 👋", 20
        karakter); boş değer boş kalıyor ve eksik değer olarak sayılıyor; kitle dışından kişi 422; önizleme hiçbir
        şey kaydetmiyor.
      - `GenerationEndpointTest`: başarılı üretim kampanyayı 1. revizyon olarak kaydediyor. Desteklenmeyen,
        geçersiz, yarım ve ulaşılamayan üretimlerin hiçbiri kampanya oluşturmuyor.
- [x] Kitle değişikliği (`CampaignAudienceTest`, referans veri setinde):
      - K1 kitleden çıkıp aynı kanallara sahip yeni bir kişi girince bütün sayılar aynı kaldı. Eski kitle
        sürümüyle onay 409 (`audience_changed`) döndü; fark girenleri ve çıkanları doğru gösterdi. Yanıttaki
        güncel sürümle onay geçti ve saklanan kitlede yeni kişi var, K1 yok.
      - SMS izninin geri çekilmesi, e-posta izninin verilmesi, telefonun değişmesi ya da silinmesi, e-posta
        adresinin, adın ya da soyadın değişmesi ve ulaşılamayan kişiye telefon eklenmesi: her biri 409 ve
        değişen alanlar doğru.
      - İzinsiz kanalın adresinin değişmesi, kitle dışındaki kişinin değişmesi ve kuralı etkilemeyen yeni bir olay
        sürümü değiştirmedi; onay geçti.
      - Onaylanan kitle kişi kişi saklandı: kanal, adres ve değerler; kullanılmayan adres tutulmuyor. Onaydan sonra
        verilen ya da geri çekilen izin saklanan kitleyi değiştirmedi.
      - `audience_since` ile fark alınıyor. Önizleme kitle sürümünü bildiriyor. `audience_version`'sız onay 422.
      - Sürüm geçici olarak yalnızca sayılardan hesaplatılınca 5 test başarısız oldu: aynı sayıda farklı kişi ve
        sayıyı değiştirmeyen dört bilgi değişikliği.
- [x] Eşzamanlılık (`CampaignConcurrencyTest`, `tests/Support/Race.php`): iki ayrı süreç, kendi veritabanı
      oturumlarıyla, aynı kampanya satırında aynı anda bekletilip birlikte bırakıldı. İki onaydan biri 200, diğeri
      409 (`already_approved`). Aynı revizyon üzerindeki iki kayıttan biri 201, diğeri 409 (`stale_revision`);
      toplam 2 revizyon. Satır kilidi geçici olarak kaldırılınca iki test de başarısız oldu: iki onay da 200 döndü,
      ikinci kayıt benzersiz kısıta takılıp 500 verdi.
- [x] Başka sitelerden gelen istekler (`SameOriginApiTest`): başka origin, aynı makinede başka port, `Origin:
      null`, yalnızca `Sec-Fetch-Site: cross-site`, HTML formu, `text/plain` içinde JSON ve yabancı host adı (DNS
      rebinding) reddediliyor; kampanya taslak kalıyor. Uygulamanın kendi sayfası onaylayabiliyor.
- [x] Vitest (`campaignEditor.test.ts`): kaydedilmemiş metin başka sekmenin yeni revizyonuna sessizce taşınmıyor ve
      çakışma olarak görünüyor; onaylı kampanyaya geçiliyor; onay engelleri. Düzenleyici her zaman son revizyona
      geçecek şekilde ya da "kaydedilmemiş değişiklik" engeli kaldırılarak bozulunca testler başarısız oldu.
      Kitle değişince onay "kitle değişti" engeliyle kapanıyor ve inceleme sonrası açılıyor. Kayıt, geri alma ve
      yeni revizyona geçiş kitleyi kendiliğinden incelenmiş saymıyor.
- [x] `make check` yeşil: 123 PHPUnit testi (740 doğrulama) ve 23 Vitest testi; Pint, ESLint, Prettier, Larastan
      ve vue-tsc temiz.
- [x] Testlerin yakaladığı hata: telefonu olmayan kişide ulaşılabilirlik `NULL` olduğu için önizleme listesinde
      ulaşılamayan kişi başa geçiyordu; düzeltildi.
- [x] Tarayıcıda manuel akış (headless Chrome 157, canlı uygulama ve sahte Claude servisi):
      - `node tests/Browser/campaign-check.mjs`, 22 kontrolün hepsi geçti:
        - Üretilen kampanya yenilemeden sonra aynı metinlerle açılıyor.
        - Kaydedilmemiş düzenleme onayı kapatıyor. Önizleme kaydedilmemiş metni seçilen kişinin değerleriyle
          gösteriyor ("Merhaba Ümran, İstanbul için %30 indirim seni bekliyor!"); başka kişi seçilince önizleme
          değişiyor.
        - 160'ı aşan SMS yazarken işaretleniyor ("en fazla 166 karakter oluyor (sınır 160); 171 / 171 alıcıda")
          ve sunucu kaydetmiyor. Geçerli düzenleme 2. revizyon oluyor ve onaylanabiliyor.
        - İki sekme: A revizyon 3'ü kaydettikten sonra B'nin revizyon 2 için onayı reddedildi ve B revizyon 3'ü
          gösterdi. B'nin revizyon 3 üzerindeki kaydı A'nın revizyon 4'ünü ezmedi; B kendi metnini korudu, çakışmayı
          gördü ve güncel hali yükledi.
        - Çift tık tek onay isteği gönderdi; revizyon 4 onaylandı ve metinler kilitlendi. B'nin ikinci onayı "zaten
          onaylandı" ile reddedildi.
        - Kitle: senaryo kendi eklediği iki deneme alıcısıyla çalıştı ve sonunda onları sildi. Sayfa açıkken biri
          kitleden çıktı, aynı kanallara sahip diğeri girdi; sayılar aynı kaldı (259 / 245 / 172 / 205). Onay
          reddedildi ve panel girenle çıkanı gösterdi; onay "inceledim" denene kadar kapalı kaldı. Ardından giren
          kişinin adı değişti; başka bir önizleme kişisi seçilince panel onay denenmeden "Ad İkinci → İkincisi"
          değişikliğiyle yeniden açıldı. İncelemeden sonra onay geçti. Saklanan 259 kişilik kitlede yeni ad var,
          çıkan kişi ve eski ad yok.
        - Başka origin'lerden (`localhost` başka port ve `127.0.0.1`) form, `no-cors` fetch ve JSON fetch ile onay ve
          düzenleme denendi. İstekler geçerli bir kitle sürümü taşıyordu. Her origin'den 4 istek uygulamaya ulaştı
          ve reddedildi; JSON fetch preflight'ta kaldı. Kampanya taslak, revizyon 1. Betik, log satırlarını
          yazılmadan saymaması için birkaç saniye bekleyecek şekilde düzeltildi.
      - `node tests/Browser/generation-check.mjs` yeni akışa uyarlandı, 15 kontrolün hepsi geçti. Tamamlanan
        üretim tek bir yeni kampanya olarak kaydediliyor ve sayfası açılıyor. Kesik üretim kaydedilmiyor. Art arda
        iki üretimde yalnızca ikincisi kaydediliyor.
- [x] Canlı uygulama: Docker portu yalnızca `127.0.0.1:8000`'de dinliyor. Mevcut veri korunarak iki migration
      çalıştı (3.000 alıcı ve 6.402 olay önce ve sonra aynı; deneme alıcılarından kalan yok). `curl` ile başka origin'den onay 403, form ile onay
      415 döndü; kampanya taslak kaldı.

Kabul senaryolarından AK-5, KT-3, ON-3, ON-6 ve TK-9'un bu aşamadaki kısmı doğrulandı. Kalan kısımları Aşama 8 ve 13'e
bağlı olduğu için ACCEPTANCE'ta henüz ✅ değiller.

**Kabul senaryoları:** AK-3, AK-4, AK-5, KT-3, KT-6, ON-1, ON-2, ON-3, ON-4, ON-5, ON-6, ON-8, ON-9, TK-9

### Aşama 8 · Gönderim, mock provider, canlı durum ve Playwright akışı ⬜

**Amaç:** Onaylanan kampanyayı kuyruk üzerinden ayrı mock provider servisine göndermek ve durumu canlı göstermek.
Akışın tamamını bir Playwright testiyle kanıtlamak. Bu aşamayla mock LLM ile uçtan uca kampanya tamamlanır.

**Kapsam:**

- Dahil:
  - Onayla birlikte, aynı transaction'da gönderim kayıtları ve işleri (Aşama 2'nin sonucuna göre).
  - Gönderim anında izin kontrolü; tekrar çalışan bir işin mesajı yeniden göndermesine karşı koruma (T-15).
  - Mock provider'ın ilk hali: ayrı bir HTTP servisi (T-14), compose'a dahil, yalnızca başarılı yanıt veriyor,
    aldığı mesajları sorgulanabilir biçimde kaydediyor.
  - Canlı durum endpoint'i ve dashboard: 1–2 sn polling, terminal durumda durur.
  - Playwright akışı (T-16): referans veri setiyle örnek brief → mock LLM taslağı → SMS metnini düzenleme → onay
    → dashboard'un terminal duruma gelmesi → mock provider kaydının kontrolü.
- Hariç: provider hataları, 429, gecikme, retry ve hız sınırı (Aşama 10–11).

**Karara bağlanacaklar:** Ö-10, Ö-11, Ö-14, Ö-15 (Ö-09 Aşama 7'de karara bağlandı: gönderim onaylanan kitleye
bağlanır)

**Tamamlanma kanıtı:**

- [ ] Feature testler şunları kapsıyor: onay ile işlerin birlikte oluşması, aynı işin iki kez çalışmasında tek
      teslim, onaydan sonra izni geri çekilen kullanıcının atlanması, yinelenen onay isteğinin yeni gönderim
      başlatmaması, önizlenen metnin gönderilenle aynı olması ve referans veri setinde 2 SMS ile 2 e-posta.
- [ ] Playwright akışı geçiyor: mock provider tam olarak 2 SMS ve 2 e-posta almış; SMS'lerin metni düzenlenmiş
      metnin kişiselleştirilmiş hali. Çalıştırma komutu ve sonucu kayda geçirildi.
- [ ] Gönderim sırasında `app` ve `queue` yeniden başlatıldığında takip kaldığı yerden sürüyor.

**Kabul senaryoları:** AK-5, AK-6, AK-7, AK-8, GN-1, GN-2, GN-10, GN-11, GN-13, KT-1, KT-2, KT-3, KT-4, KT-5,
KT-7, KT-9, ON-3, ON-6, ON-7, TK-1, TK-2, TK-5, TK-6, IS-3, IS-9

---

## D · Gerçek Claude ve sağlamlaştırma

### Aşama 9 · Gerçek Claude entegrasyonu ⬜

**Amaç:** Mock LLM'in yerine, aynı şemayı kullanan gerçek Claude'u bağlamak; Claude'a özgü hata ve belirsizlik
durumlarını ele almak.

**Kapsam:**

- Dahil:
  - Anthropic SDK ile çağrı, prompt ve yapılandırılmış çıktı.
  - Gerçek stream'in Aşama 3'teki hattan akması ve kullanıcı iptal edince çağrının kesilmesi.
  - Hata türleri: API hatası, 429, ret (`refusal`), `max_tokens` sınırı.
  - Belirsiz ya da karşılanamayan brief.
  - Prompt injection'a karşı önlemler.
  - API key yokken davranış.
  - Mock LLM'in şeması gerçek Claude ile uyumsuz çıkarsa şemanın düzeltilmesi; testler aynı şemayı kullanmaya
    devam eder.
- Hariç: gönderim hattının sağlamlaştırılması (Aşama 10–12).

**Karara bağlanacaklar:** Ö-02 (çağrı yapısı), Ö-04 (API hataları), Ö-07, Ö-21, Ö-22, Ö-23

**Tamamlanma kanıtı:**

- [ ] Feature testler (gerçek ağ olmadan, Claude hatalarını taklit ederek): API hatası, 429, ret, `max_tokens` ve
      iptal durumları ile belirsiz brief'te varsayımların gösterilmesi.
- [ ] `make test` key olmadan ve ağ erişimi olmadan geçiyor; Playwright akışı mock LLM ile geçmeye devam ediyor.
- [ ] Gerçek key ile manuel deneme (kullanıcının key'i ve onayıyla): örnek brief'te kural, kişi sayısı ve akan
      içerik ekranda görüldü. İlk parçanın gelme süresi, toplam süre ve token kullanımı kayda geçirildi.

**Kabul senaryoları:** AK-1, AK-2, AI-1, AI-4, AI-7, AI-8, AI-10, AI-11, AI-12, AI-13, AI-14, AI-15

### Aşama 10 · Sağlamlaştırma: provider hataları ve retry ⬜

**Amaç:** Hata, gecikme, 429 ve yanıt kaybı altında hiçbir mesajın kaybolmadığını ve hiçbir mesajın iki kez
teslim edilmediğini göstermek.

**Kapsam:**

- Dahil: mock provider'a hata, gecikme, 429 ve "kabul edip yanıtı kaybetme" modları; retry ve bekleme; zaman
  aşımı; geçici ve kalıcı hata ayrımı; worker çökmesi provası.
- Hariç: hız sınırı (Aşama 11).

**Karara bağlanacaklar:** Ö-11 (provider tarafı), Ö-12, Ö-15

**Tamamlanma kanıtı:**

- [ ] Feature testler: 5xx sonrası retry ile başarı, 4xx'te retry olmaması, 429'da bekleme, yanıt kaybında tek
      teslim ve azami denemeden sonra "başarısız" durumu.
- [ ] Hata oranı yüksek bir provider'la seed'in tamamına gönderim: mock provider kaydında her (kişi, mesaj) en
      fazla bir kez yer alıyor ve sayımlar tutarlı. Sonuç kayda geçirildi.
- [ ] Gönderim ortasında `docker compose restart queue`: gönderim tamamlanıyor, çift teslim yok.

**Kabul senaryoları:** GN-2, GN-4, GN-5, GN-6, GN-7, GN-8, GN-9

### Aşama 11 · Sağlamlaştırma: hız sınırı ⬜

**Amaç:** Kanal başına saniyede 100 mesaj üst sınırının hiçbir koşulda aşılmadığını göstermek.

**Kapsam:** Hız sınırlayıcı, birden fazla worker ve eşzamanlı kampanyalar altında çalışması ve ölçüm.

**Karara bağlanacaklar:** Ö-13

**Tamamlanma kanıtı:**

- [ ] Birim test: hız sınırlayıcı, zamanı kontrol edilen bir ortamda doğru davranıyor.
- [ ] Ölçüm: iki kampanya eşzamanlı gönderilirken mock provider zaman damgalarına göre her kanalda herhangi bir
      1 saniyelik pencerede en fazla 100 mesaj gidiyor. Gözlenen en yüksek değer ve toplam süre kayda geçirildi.

**Kabul senaryoları:** GN-3, GN-5, GN-12

### Aşama 12 · Sağlamlaştırma: metrics ve health ⬜

**Amaç:** Metrics endpoint'ini sunmak, health check'i veritabanı ve kuyruk kontrolüyle genişletmek ve dashboard'a
kanal bazında ayrıntı eklemek.

**Kapsam:** Metrics endpoint'i, hazır olma kontrolü ve dashboard'da kanal ayrıntısı ve hata nedenleri.

**Karara bağlanacaklar:** Ö-16, Ö-17

**Tamamlanma kanıtı:**

- [ ] Feature testler: metrics değerleri veritabanıyla tutarlı; veritabanına erişilemezken health check sağlıksız
      yanıt veriyor.
- [ ] Manuel: gönderim sürerken metrics değerleri değişiyor.

**Kabul senaryoları:** AK-7, IS-1, IS-2

---

## E · Arayüz

### Aşama 13 · Arayüzün olgunlaştırılması ⬜

**Amaç:** Akışı pazarlamacı için anlaşılır ve dayanıklı hale getirmek.

**Kapsam:**

- Yükleniyor, boş ve hata durumları.
- Sayfa yenileme ve derin linkler (Vue Router ve kampanya adresi Aşama 7'de eklendi).
- Polling sırasındaki ağ hataları.
- Karakter sayaçları ve kaydedilmemiş değişiklik uyarısı (ilk hali Aşama 7'de).
- Erişilebilirlik, farklı ekran boyutları ve görsel tasarım.

**Karara bağlanacaklar:** Ö-28'in kalanı (Ö-26 Aşama 6'da, Ö-20 Aşama 7'de karara bağlandı)

**Tamamlanma kanıtı:**

- [ ] TK senaryoları için tarayıcıda yapılan manuel kontroller, tarih ve sonuçlarıyla kayda geçirildi.
- [ ] `make check` ve Playwright akışı yeşil.

**Kabul senaryoları:** TK-4, TK-5, TK-7, TK-8, TK-9

---

## F · Bonuslar (zaman kalırsa)

Şartnamede isteğe bağlıdırlar (B-1 – B-4). Planımız, çekirdek akış (Aşama 0–13) zamanında biterse dördünü de
yapmaktır. Her bonusa başlamadan önce teslime kalan süre kullanıcıyla birlikte değerlendirilir. Teslim provası
(Aşama 18) için her zaman yeterli süre bırakılır. Yetişmeyen bonuslar README'de belirtilir.

### Aşama 14 · Bonus: CI pipeline (B-4) ⬜

**Amaç:** Her push ve pull request'te kalite kapılarını otomatik çalıştırmak. Maliyeti düşük olduğu için kullanıcı
isterse daha erken bir aşamaya alınabilir.

**Kapsam:** CI'da `make check`; Playwright akışının CI'da çalışıp çalışmayacağı.

**Karara bağlanacaklar:** Ö-29

**Tamamlanma kanıtı:**

- [ ] Bir push sonrası pipeline yeşil; bilerek bozulan bir testle pipeline kırmızı. İkisinin bağlantısı kayda
      geçirildi.

**Kabul senaryoları:** BN-4

### Aşama 15 · Bonus: zamanlanmış gönderim (B-1) ⬜

**Amaç:** Onaylanan kampanyanın ileri bir zamanda gönderilmesi.

**Kapsam:** Gönderim zamanının seçilmesi, o zamana kadar gönderimin beklemesi ve dashboard'da gösterilmesi.

**Karara bağlanacaklar:** Ö-30

**Tamamlanma kanıtı:**

- [ ] Zamanı kontrol edilen feature test: zamandan önce gönderim yok, zamanı gelince gönderim başlıyor.

**Kabul senaryoları:** BN-1

### Aşama 16 · Bonus: A/B varyantları (B-2) ⬜

**Amaç:** Bir kampanyada iki içerik varyantı üretmek ve alıcıları bunlar arasında bölmek.

**Kapsam:** Varyant üretimi ve doğrulaması, alıcıların bölünmesi ve sonuçların varyant bazında gösterilmesi.

**Karara bağlanacaklar:** Ö-31

**Tamamlanma kanıtı:**

- [ ] Feature test: her alıcı tam olarak bir varyant alıyor ve iki varyant da kanal limitlerine uyuyor.

**Kabul senaryoları:** BN-2

### Aşama 17 · Bonus: kullanıcının diline göre içerik (B-3) ⬜

**Amaç:** Alıcının diline göre içerik üretmek ve göndermek.

**Kapsam:** Alıcı dili, dil bazında içerik üretimi ve doğrulaması, varsayılan dil.

**Karara bağlanacaklar:** Ö-32

**Tamamlanma kanıtı:**

- [ ] Feature test: farklı dillerdeki alıcılar kendi dillerindeki içeriği alıyor; dili desteklenmeyen alıcıya
      varsayılan dil gidiyor.

**Kabul senaryoları:** BN-3

---

## G · Teslim

### Aşama 18 · Teslim provası ⬜

**Amaç:** Değerlendiricinin göreceği durumu temiz bir ortamda baştan sona denemek.

**Kapsam:**

- Temiz klonda ön planda `docker compose up` (seed ve mock provider dahil), `make test` ve Playwright akışı.
- README'nin son hali: kurulum, mimari ve yetişmeyen kısımlar (atlanan bonuslar dahil).
- DECISIONS'ın gözden geçirilmesi.
- `ai-sessions/` export'larının tamam ve temiz olduğunun kontrolü.
- Sır taraması.

**Tamamlanma kanıtı:**

- [ ] Temiz klonda düz `docker compose up`: uygulama, seed ve mock provider hazır. Örnek brief ile uçtan uca demo
      yapıldı.
- [ ] Temiz klonda `make test` ve Playwright akışı geçiyor.
- [ ] `grep` taramasında repoda ve `ai-sessions/` dizininde key ya da kişisel bilgi çıkmıyor. Her çalışma
      oturumunun export'u mevcut.
- [ ] README'deki "yetişmeyenler" listesi ACCEPTANCE'taki ⬜ durumlarıyla tutarlı.

**Kabul senaryoları:** AK-8, AI-15, IS-4, IS-6, IS-7, IS-8
