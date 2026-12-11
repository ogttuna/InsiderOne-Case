# Geliştirme planı

Bu belge projenin geliştirme geçmişini, ele alınan tasarım konularını ve çalıştırılan kontrolleri kaydeder.
Aşama kayıtları yazıldıkları tarihin kapsamını gösterir; sonraki düzeltmeler tarihli eklerde bulunur.
Güncel davranış ve sınırlar README ile DECISIONS'tadır. Kimlikler (`R-`, `T-`, `Ö-`, `B-`)
[REQUIREMENTS.md](REQUIREMENTS.md), senaryolar (`AK-`, `GN-` vb.) [ACCEPTANCE.md](ACCEPTANCE.md) dosyasındadır.

## Geliştirmede izlenen yöntem

1. **Kanıt olmadan tamamlandı yok.** Bir aşama ancak "Tamamlanma kanıtı" altındaki her madde gerçekten
   çalıştırılıp sonucu yazıldıktan sonra ✅ olur. Çalıştırılmamış bir test, deney ya da ölçüm çalıştırılmış gibi
   yazılmaz. Kısmen yapılan iş, neyin yapılmadığıyla birlikte açıkça not edilir.
2. **Kanıt kaydı.** Her kanıt, aşamanın altına tarih, komut ya da test adı ve kısa sonuçla işlenir.
3. **Önce karar, sonra kod.** Aşamaların tasarım konuları (`Ö-xx`) ilgili aşamada ele alındı. Sonuçları
   [DECISIONS.md](../DECISIONS.md) dosyasına yazıldı; güncel karar dizini REQUIREMENTS §11'dedir.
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
| 8     | Gönderim, mock provider, canlı durum ve Playwright akışı               | C · Mock LLM ile uçtan uca kampanya    | ✅    |
| 9     | Gerçek Claude entegrasyonu                                             | D · Gerçek Claude ve sağlamlaştırma    | ✅    |
| 10    | Sağlamlaştırma: provider hataları ve retry                             | D · Gerçek Claude ve sağlamlaştırma    | ✅    |
| 11    | Sağlamlaştırma: hız sınırı                                             | D · Gerçek Claude ve sağlamlaştırma    | ✅    |
| 12    | Sağlamlaştırma: metrics ve health                                      | D · Gerçek Claude ve sağlamlaştırma    | ✅    |
| 13    | Arayüzün olgunlaştırılması                                             | E · Arayüz                             | ✅    |
| 14    | Bonus: CI pipeline (B-4)                                               | F · Bonuslar           | ✅    |
| 15    | Bonus: zamanlanmış gönderim (B-1)                                      | F · Bonuslar           | ✅    |
| 16    | Bonus: A/B varyantları (B-2)                                           | F · Bonuslar           | ✅    |
| 17    | Bonus: kullanıcının diline göre içerik (B-3)                           | F · Bonuslar           | ✅    |
| 18    | Teslim provası                                                         | G · Teslim                             | ✅    |
| 19    | Çakışma kutusu ve arayüz cilası                                         | G · Teslim                             | ✅    |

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

**Ele alınan tasarım konuları:** Yeni seçim yok. Deney T-04 ve T-15'i sınadı; mevcut database queue seçimi doğrulandı.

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

**Ele alınan tasarım konuları:** Ö-03, Ö-19 (ikisi de karara bağlandı; DECISIONS §5 ve §6)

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

**Ele alınan tasarım konuları:** Ö-25 (karara bağlandı; DECISIONS §12)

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

**Ele alınan tasarım konuları:** Ö-01 (karara bağlandı; DECISIONS §13)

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

**Ele alınan tasarım konuları:** Ö-02 (şema), Ö-04 (geçersiz çıktı), Ö-05, Ö-06, Ö-07 (desteklenmeyen isteğin nasıl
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

**Ele alınan tasarım konuları:** Ö-06 (önizleme), Ö-08, Ö-09 (Aşama 8'den öne alındı), Ö-18, Ö-20, Ö-28 (karakter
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

### Aşama 8 · Gönderim, mock provider, canlı durum ve Playwright akışı ✅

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

**Ele alınan tasarım konuları:** Ö-10, Ö-11, Ö-14, Ö-15 (karara bağlandı; DECISIONS §17). Ö-09 Aşama 7'de karara
bağlandı: gönderim onaylanan kitleye bağlanır. Kullanıcı bu turda Aşama 8, 10 ve 11'i birlikte istedi.

**Tamamlanma kanıtı** (2026-12-02):

- [x] Feature testler (`DeliveryTest`, referans veri setinde; provider HTTP katmanında taklit edildi, işler
      Laravel'in gerçek worker'ıyla çalıştı):
      - Onay 4 mesaj ve 4 iş yazıyor: SMS K1 ve K2'ye, e-posta K1 ve K3'e; metinler onaylanan revizyonun kişiye
        göre doldurulmuş hali. Sayılar onaylanan kitleninkine eşit.
      - `jobs` tablosuna yazma veritabanında zorla hata verdirilince onay, mesaj ve iş kalmıyor (500).
      - Yinelenen onay 409 `already_approved`, yeni mesaj ya da iş yok. `CampaignConcurrencyTest`: iki süreçten
        aynı anda onayda tek onay, 4 mesaj, 4 iş.
      - İşler yeniden kuyruğa konunca provider'a yeni çağrı gitmiyor. `sending`'de kalan mesaj aynı anahtarla
        yeniden çağrılıyor ve provider'da yine tek kayıt var.
      - Onaydan sonra: SMS izni geri çekilen (`consent_withdrawn`), e-postası silinen (`address_missing`),
        e-postası değişen (`address_changed`) ve silinen kişi (`recipient_deleted`) atlanıyor; provider'a çağrı
        yok. Kitleye sonradan uyan K5 eklenmiyor.
      - Önizleme ile gönderilen aynı: onaydan sonra K2'nin adı değişse de önizleme ve provider "Mehmet" gösteriyor.
      - Boş değer boş gidiyor; ham `{{first_name}}` ya da uydurma yedek yok.
      - Gönderim eklenmeden önce onaylanmış kampanya `not_sent`; işi ve mesajı yok. Taslak `draft`.
- [x] Playwright (`make e2e`; ayrı yığın, yalnızca referans veri seti), 2 test geçti (47,5 sn):
      - Örnek brief, sahte Claude taslağı, SMS'i "E2E {{first_name}}: …" olarak düzenleyip kaydetme (revizyon 2),
        Ayşe için önizleme, onay ve takip ekranına geçiş. Ekran `done`'a geldi ve polling durdu. Provider tam olarak
        2 SMS (Ayşe ve Mehmet için düzenlenmiş metin) ve 2 e-posta (k1, k3) aldı; 4 farklı anahtar.
      - Geç yanıt: ilk takip yanıtı ("gönderiliyor", 4 bekleyen) gönderim bitene kadar tutuldu, sonra teslim
        edildi; ekran `done` ve 0 bekleyende kaldı.
      - Sayfa yenilenince durum sunucudan geldi; provider'a yeni çağrı gitmedi. Onaylı kampanyanın sayfası
        önizlemeyi onaylanan kitleyle gösterdi ve takip ekranına bağlantı verdi.
      - İkinci test: provider her çağrıya 429 dönerken sayfa yenilendi (gönderim sürüyor, polling açık) ve sekme
        kapatıldı. 429 kapatılınca gönderim sunucuda tamamlandı. Yeniden açılan sayfa `done` gösterdi; sonraki 3 sn'de
        takip isteği gitmedi; her adres bir kez kabul edildi.
- [x] Gönderim sırasında `app` ve `queue` yeniden başlatıldı (`tests/Experiments/delivery-load.sh`, Aşama 10
      deneyi). Uygulama dönünce takip endpoint'i kaldığı yerden sürüyordu (ör. 1854/2242 ve 460/1987 sonuçlanmış,
      `sending`), gönderim tamamlandı ve endpoint `done` gösterdi.
- [x] Mevcut tarayıcı kontrolleri yeni akışa uyarlandı ve geçti: `campaign-check.mjs` 22/22 (onay artık takip
      ekranını açıyor), `generation-check.mjs` 15/15. Üretim kontrolü kampanyaları liste uzunluğuyla saydığı için
      kampanya sayısı 20'yi geçince yanlış sonuç veriyordu; numarayla sayacak şekilde düzeltildi.
- [x] Geliştirme yığını (`make restart`): 6 eski onaylı kampanyanın hepsi `not_sent`, mesajı ve işi yok. Tarayıcı
      kontrollerinin onayladığı 4 kampanya mock provider'a gitti (1.500 çağrı, 1.500 kabul); kontrolün sonunda sildiği
      kendi deneme alıcılarının mesajları `skipped`. 3.000 alıcı ve 6.402 olay korunuyor.
- [x] `make check` geçti: Pint, ESLint, Prettier, Larastan, vue-tsc, PHPUnit 142 test (1.289 doğrulama) ve Vitest
      31 test (mock provider'ın kendi 4 testi dahil).

**İkinci tur** (2026-12-02; kullanıcının soruları, kararlar DECISIONS §17–18). Bulunan her hata önce eski kodda kalan
bir testle gösterildi, sonra düzeltildi:

- [x] Uzun metin: 40 aile emojili konu (ekranda 40 karakter, 280 kod noktası) onayda 500 veriyordu, çünkü
      `messages.subject` `varchar(255)` idi. Ekranda ham SQL hatası görünüyordu. Sütunlar yeni migration ile `text`
      yapıldı. `DeliveryTest` eski şemada 500 aldı; düzeltmeyle konu ve 12.000 "ğ"li gövde provider'a aynen ulaştı.
- [x] Mock provider gövdeyi 64 KB ile sınırlıyordu; kaçışlı JSON'da 12.000 "ğ" yaklaşık 72 KB eder. Vitest testi
      eski kodda 400 aldı. Sınır artık 1 MiB ve bayt sayılıyor; iki parçaya bölünmüş "ğ" de bozulmuyor.
- [x] Cevabı kaybolan onay: ekran, onay sunucuda geçmiş olsa da "Onay verilmedi" diyordu. Artık cevapsız (bağlantı
      hatası ya da 5xx) onayda kampanyayı yeniden okuyor. Playwright'ta onay isteği sunucuya ulaştıktan sonra cevabı
      düşürüldü: ekran takip ekranına geçti, tek onay. Eski `approve()` geri konup yalnızca bu test çalıştırılınca
      test kaldı: ekran "Onay verilmedi: Sunucuya ulaşılamadı." yazdı ve onay düğmesi açık kaldı.
- [x] `make e2e`, 3 test geçti (1,1 dk; belgeler güncellendikten sonraki son çalıştırma 51,9 sn): önceki iki akış (ikincisine cevabı kaybolan onay eklendi) ve uzun metinler.
      Uzun metin testi düzeltmeden önceki çalıştırmada onayda kaldı; bu hata böyle bulundu.
- [x] `make check` geçti: PHPUnit 152 test (1.361 doğrulama), Vitest 32 test, Pint, ESLint, Prettier, Larastan,
      vue-tsc.
- [x] Geliştirme yığını (`make restart`): yeni migration uygulandı (`messages.subject` artık `text`), worker'lar ve
      mock provider yeni kodla çalışıyor. 3.000 alıcı, 6.402 olay, 35 kampanya ve 1.504 mesaj korunuyor.
- Tarayıcı kontrolleri (`tests/Browser/*.mjs`) bu turda çalıştırılmadı. Geliştirme veritabanına ve provider'ına
  yazıyorlar; kullanıcı testlerin geliştirme verisine dokunmamasını istedi.

**Üçüncü tur** (2026-12-02; kullanıcının istekleri, kararlar DECISIONS §7 ve §17). Bulunan her hata önce eski kodda
kalan bir testle gösterildi, sonra düzeltildi:

- [x] Yanlış veritabanına yönlendiren eski ayarlar, geçici bir PostgreSQL sunucusunda (`wrong_target`,
      `wrong_target_test`) denendi:
      - Düzeltmeden önce, eski komutlarla: uçtan uca `app` servisi 17 tablo ve 6 alıcı yazdı, `queue` worker'ı
        başladı. Eski `TestCase`, kalmış bir config cache'iyle `wrong_target_test`'te 17 tablo oluşturdu.
      - Düzeltmeden sonra `tests/Experiments/wrong-database.sh`: 6 durumun hepsi yazmadan durdu. Durumlar: uçtan uca
        `app` ve `queue`, ortam değişkenleriyle ve kalmış config cache'iyle; PHPUnit, `wrong_target`'a ve
        `wrong_target_test`'e giden cache'le. Sonunda iki veritabanında da 0 tablo.
      - Gerçek uçtan uca yığında koruma geçti: yük deneyinin kayıtlarında `app` ve `queue` her başlangıçta,
        yeniden başlatmalar dahil 12 kez "isolated database confirmed" yazdı.
- [x] Onay cevabı:
      - `api.test.ts` (Vitest): gövdesi yarım kalan ve `data`sız 2xx eski kodda başarı sayıldı (4 testten 2'si
        kaldı). Artık `unreadable_answer`.
      - `approval-answer.spec.ts` (Playwright): eski ekranla 3 testin üçü de kaldı.
        1. Yarım gövdeli 200'den sonra onaylanmış kampanyanın takip ekranına geçilmedi.
        2. Kontrol ilk onaydan önce dönünce, onay sunucuda sürerken kırmızı bir hata gösterildi.
        3. Kontroller bitip onay hâlâ belirsizken "Onay verilmedi: Sunucuya ulaşılamadı." yazdı.
      - Şimdi üçü de geçiyor:
        1. Ekran sunucuya soruyor ve takip ekranına geçiyor.
        2. Mavi bilgi notu çıkıyor; kesin sonuç gösterilmiyor ve onay düğmesi kapalı. Tutulan istek sonra
           geçince ekran takip ekranına geçiyor.
        3. "Onayın sonucu henüz belli değil" yazıyor ve düğme açılıyor. Tutulan istek geçtikten sonra yeniden
           onaylamak takip ekranını açıyor (sayfadan iki onay isteği çıktı).
- [x] Tarayıcı senaryoları izole ortama taşındı (`tests/e2e/campaign.spec.ts`, 4 test):
      - yenileme, düzenleme, önizleme ve geçersiz düzenleme;
      - iki sekme ve çift tık;
      - inceleme sonrası kitle değişikliği: izole veritabanına kendi alıcılarını yazar ve sonunda siler; yazmadan
        önce sunucuyu `cluster_name` ile doğrular;
      - başka origin.

      Başka origin testinin ilk sürümünde saldırgan sayfa `page.route` ile verildi. Chrome bu sayfanın yerel adrese
      isteklerini kendisi durdurdu (`ERR_FAILED`, `ERR_BLOCKED_BY_LOCAL_NETWORK_ACCESS_CHECKS`); istekler uygulamaya
      hiç ulaşmadı ve test kaldı. Sayfa artık gerçek bir yerel sunucudan geliyor: `localhost` ve `127.0.0.1`
      üzerindeki başka bir porttan gelen 6 istek uygulamaya ulaştı ve hepsi 403 aldı. JSON `fetch`'i tarayıcı
      durdurdu; kampanya değişmedi. `tests/Browser/campaign-check.mjs` silindi. `generation-check.mjs` duruyor;
      geliştirme verisine yazdığı için çalıştırılmadı.
- [x] `make check` geçti: Pint, ESLint, Prettier, Larastan, vue-tsc, PHPUnit 154 test (1.459 doğrulama), Vitest
      37 test. İlk denemede Prettier iki test dosyasında, Larastan yeni testte 4 tip hatası buldu; düzeltildi.
- [x] `make e2e`: 10 test geçti (1,5 dk): `approval-answer` 3, `campaign` 4, `delivery` 3.
- [x] Geliştirme yığını (`make restart`): migration `2026_12_03_000003` uygulandı, worker'lar yeni kodla çalışıyor.
      Öncesi ve sonrası aynı: 3.000 alıcı, 6.402 olay, 35 kampanya, 1.504 mesaj; `jobs` ve `failed_jobs` boş.
- [x] **Sonradan düzeltme (2026-12-03, kullanıcının bulduğu hata).** Onay cevabı gelmeden Sistem durumu'na geçen
      kullanıcıyı geç gelen cevap eski kampanyanın takip ekranına götürüyordu (DECISIONS §17). Yeni uçtan uca test
      (`approval-answer.spec.ts`, son test) cevabı kullanıcı sayfadan çıkana kadar tutar. Eski kodda kırmızıydı:
      beklenen `/system`, gelen `/campaigns/1/delivery`. Düzeltmeden sonra `approval-answer.spec.ts`'in 4 testi de
      geçti; kullanıcı Sistem durumu'nda kaldı, gönderim 2 SMS ve 2 e-postayla tamamlandı.

**Kabul senaryoları:** AK-5, AK-6, AK-7, AK-8, GN-1, GN-2, GN-10, GN-11, GN-13, KT-1, KT-2, KT-3, KT-4, KT-5,
KT-7, KT-9, ON-3, ON-6, ON-7, TK-1, TK-2, TK-5, TK-6, IS-3, IS-9

---

## D · Gerçek Claude ve sağlamlaştırma

### Aşama 9 · Gerçek Claude entegrasyonu ✅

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

**Karara bağlananlar:** Ö-02, Ö-04, Ö-07, Ö-21, Ö-22, Ö-23. Ö-21'in sınırları gerçek denemeden sonra şimdilik
değiştirilmedi.
Kararlar DECISIONS §20'de.

**Tamamlanma kanıtı:**

- [x] Feature testler (2026-12-02; gerçek ağ ve anahtar yok, Claude SDK'nın HTTP katmanı taklit edildi;
      `ClaudeCallTest` 27 test, `GenerationEndpointTest` 21 test):
      - İki çağrı da JSON şemasıyla, `effort: low`, `max_tokens` 4.000 / 8.000 ve `claude-sonnet-5-5` ile gidiyor.
        Brief'in içine yazılmış `</brief>` ve `<brief>` etiketleri prompt'a geçmiyor. Her deneme kendi zaman
        sınırlarıyla gidiyor.
      - 429 (`retry-after: 2`): 2 sn beklenip bir kez daha deneniyor, üretim tamamlanıyor. 429 üç kez arka arkaya
        gelince 2 denemeden sonra `rate_limited`. `retry-after: 120` bütçeye sığmadığı için hiç beklenmeden
        `rate_limited` ve "120 sn sonra yeniden deneyin" gösteriliyor.
      - İçerik çağrısında akış başlamadan 529: bir kez daha deneniyor ve üretim tamamlanıyor. Akışın ortasında
        gelen `event: error`: `incomplete` ile bitiyor, içerik çağrısı tekrarlanmıyor.
      - 401, 403, 404, 400 → `configuration`; 402 ve harcama limiti 429'u → `account`. Hiçbiri tekrar denenmiyor.
        529 ve 500 iki kez deneniyor, sonra `unavailable`. `x-should-retry: false` ile tek deneme. Bağlantı hatası
        bir kez daha deneniyor. Bağlantıyı kabul edip hiç yanıt vermeyen yerel bir sokete uygulamanın kendi
        taşıyıcısıyla giden çağrı, 2 sn'lik bütçeyle 2,27 sn'de `unavailable` ile bitiyor; tekrar denenmiyor.
      - Ret (`refusal`) iki çağrıda da `refused`. `max_tokens` iki çağrıda da `incomplete`. Hiçbirinde kayıt yok.
      - Gerçek modda anahtar boşsa hiç istek yapılmadan `configuration` dönüyor ve ana sayfa açılıyor. Tanınmayan
        mod ve `effort` de `configuration` veriyor; sessiz bir varsayılana dönülmüyor.
      - Sayfa modu ve modeli gösteriyor, anahtarı göstermiyor. Her çağrı token'larıyla ve bunların kesinliğiyle
        (`usage`) günlüğe yazılıyor; anahtar günlükte yok. İçerik akışında boş canlı tutma satırları var.
      - Belirsiz brief (`unclear`) ve desteklenmeyen istek (`unsupported`) `needs_changes` ile bitiyor; yalnızca
        kitle çağrısı yapılıyor. "ok" yanıtında sorun listelenirse, "needs_changes" yanıtında kural gelirse ya da
        alan eksikse `invalid_output`.
- [x] İki süre (DECISIONS §20) yavaş yanıt veren yerel bir sunucu sürecine karşı, uygulamanın kendi taşıyıcısıyla
      ve kısa sınırlarla test edildi (`ClaudeTimeLimitsTest`, 4 test, 2026-12-02):
      - İçerik yanıtı hiç başlamıyor; bütçe 2 sn, yanıt sınırı 6 sn: 2,3 sn'de `unavailable`. Beklemeyi bütçe
        bitirdi, yanıt sınırı değil.
      - Bütçe tekrarı da kapsıyor: 4 sn bütçe, 1 sn sessizlik sınırı; iki deneme, sonra `unavailable`.
      - Yanıt 0,8 sn'de başlıyor, sonra yalnızca ping geliyor; yanıt sınırı 2 sn: 2,85 sn'de `incomplete` ("yanıt
        başladıktan sonra 2 sn içinde tamamlanmadı"). Süre yanıt başlayınca sayılmaya başlıyor. Kampanya
        kaydedilmiyor; günlükte `too_slow`, `usage: incomplete`, çıkış token'ı yok.
      - Yanıt başlayıp susuyor; 1 sn sessizlik sınırı: 1,04 sn'de `incomplete`.

      İlk sürümde içerik çağrısı yanıtın başlamasını 60 sn'lik bütçeyle değil 180 sn ile bekliyordu ve yanıt
      başladıktan sonra toplam süre sınırı yoktu (DECISIONS §20). Bu testler o hatayı yakalıyor (aşağıda).
- [x] Testlerin hatayı yakaladığı denendi (2026-12-02), her biri ayrı ayrı bozulup geri alındı:
      - 3 denemeye izin verilince 4 test başarısız oldu.
      - Bekleme bütçesi kontrolü kaldırılınca 1 test başarısız oldu.
      - `max_tokens` başarı sayılınca 3 test başarısız oldu.
      - Boş canlı tutma satırı kaldırılınca 1 test başarısız oldu.
      - İçerik çağrısında Guzzle `timeout`'u yine 180 sn (testte 6 sn) yapılınca 1 test başarısız oldu: 6,28 sn
        bekledi.
      - Yanıt süresi sınırı (`AnswerTimeLimit`) kaldırılınca 1 test başarısız oldu: yanıt 10,86 sn sürdü.
- [x] Sayfadan ayrılma (kullanıcının bulduğu hata, DECISIONS §15; 2026-12-03). Üretim sürerken başka bir kampanya
      açılınca istek arkada sürüyor ve taslak kampanya olarak kaydediliyordu. Artık ekran kapanınca istek iptal
      ediliyor. Testler izole yığında, geliştirme verisine dokunmadan yapıldı:
      - Vitest: ekranın kapsamı kapanınca istek iptal ediliyor; sonradan gelen `done` işlenmiyor.
      - `generation-leave.spec.ts` (2 test, sahte Claude): kitle hazırlanırken (`#slow-audience`, 3 sn) ve içerik
        akarken (ilk metin ekrandayken) listeden başka bir kampanya açılıyor. İki durumda da açılan sayfa
        değişmiyor, Claude çağrısı tamamlanmıyor (sahte servis `closed` diyor), kampanya sayısı aynı kalıyor ve
        geri dönülünce üretim ekranı boş açılıyor.
      - Ön yüzdeki iptal kaldırılınca iki test de başarısız oldu: sahte servis içerik çağrısını `completed`
        bildirdi. Hata buydu.
      - Ana makineden Docker'ın port vekili üzerinden (izole yığın, port geçici olarak `127.0.0.1:18000`'e
        açıldı), bağlantı yarıda kapatılarak her durum 3 kez denendi. Kitle hazırlanırken kapatınca içerik çağrısı
        yine başladı ve ilk 1–2 parçada kesildi. İçerik akarken kapatınca akış 65 parçanın 15'inde kesildi (yaklaşık
        0,85 sn sonra). Hiçbirinde kampanya kaydedilmedi.
      - Kitle sayımından ve kayıttan önce bağlantıyı yoklayan boş satırlar da denendi, sonra kaldırıldı. İzole
        testte gerekmediler; port vekili üzerinden içerik çağrısını engellemediler, yalnızca 1–2 parça erken
        kestiler.
- [x] `make check` yeşil (2026-12-03; gerçek denemeden sonra yeniden çalıştırıldı, aynı sonuç): anahtarsız ve
      ağsız 190 PHPUnit testi (1.680 doğrulama) ve 40 Vitest testi; Pint, ESLint, Prettier, Larastan ve vue-tsc
      temiz.
- [x] `make e2e` (2026-12-03): 14 test geçti, 1 test atlandı (gerçek Claude ekran testi, yalnızca deneme
      betiğiyle çalışır). Yeni `generation.spec.ts`:
      - ekran "Mock" modunu gösteriyor;
      - yaş isteği "Desteklenmiyor", "Sadık müşterilere bir şeyler gönder." "Kitle belirsiz" ve "Teklif belirsiz"
        olarak listeleniyor;
      - kitle ve taslak görünmüyor, kampanya sayfası açılmıyor.

      İlk çalıştırmada `campaign.spec.ts`'in NDJSON yardımcısı boş satırda kırıldı (4 test). Yardımcı da ekran
      gibi boş satırı atlayacak biçimde düzeltildi.
- [x] Deneme betiğinin ücretsiz provası (`TRIAL_MODE=fake tests/Experiments/claude-real.sh`, 2026-12-02, izole
      yığın). Betik artık her denemeyi beklenen sonuçla karşılaştırıyor (`result.txt`):
      - ekran, yaş, belirsiz, injection, iptal ve iptalin günlük kaydı: PASS. Ekranda kitle 875 ms, ilk metin
        1.677 ms, kayıt 4.642 ms.
      - İptal edilen içerik çağrısı günlükte `aborted_by_client`, `usage: incomplete`; özet çıkış token'ını "?"
        yazdı ve toplamı "en az" diye verdi.
      - `max-tokens` ve `wrong-key` FAIL oldu (ikisi de `done`): sahte servis token sınırı uygulamıyor, anahtar da
        denetlemiyor. Betik "TRIAL FAILED" yazıp 1 ile çıktı; kayıtlar (`result.txt`, akışlar, ekran görüntüleri,
        günlük) `storage/experiments/claude-real/20261202T191547Z-fake/` altında kaldı.
      - Bu iki deneme sahte modda artık SKIP (nedeniyle) işaretleniyor. Yalnızca bu iki adımla yeniden
        çalıştırıldı: SKIP, çıkış kodu 0.
- [x] Gerçek API, uydurma anahtar (`CONFIRM_REAL_CLAUDE=1 ONLY=wrong-key tests/Experiments/claude-real.sh`,
      2026-12-02, izole yığın):
      - Claude 401 `authentication_error` döndü (request id `req_011ChdNNBG7mZfMqmKw4ffoJ`).
      - Ekrana giden olay: `configuration`, "Claude API anahtarı geçersiz ya da iptal edilmiş (401)".
      - Tek deneme yapıldı, tekrar denenmedi; 379 ms sürdü. Claude token bildirmedi; istek reddedildiği için
        üretim olmadı.
      - İzole yığının sayfası `content="real" … data-ready="false"` gösterdi (yığında anahtar yoktu).
- [x] Ön yüz paketinde anahtar biçiminde bir dize yok. Pakette geçen tek ilgili metin arayüzdeki "ANTHROPIC_MODE"
      adı.
- [x] Gerçek anahtarla deneme (kullanıcının anahtarı ve onayıyla, tek çalıştırma:
      `CONFIRM_REAL_CLAUDE=1 tests/Experiments/claude-real.sh`, 2026-12-03, izole yığın, `claude-sonnet-5-5`).
      Sekiz kontrolün hepsi PASS. Kayıtlar `storage/experiments/claude-real/20261203T120205Z-real/` altında (git
      dışında); anahtar kayıtlarda yok. Geliştirme yığını sahte modda kaldı.
      - Örnek brief, tarayıcıda:
        - Kural: İstanbul, son 30 günde sepete ekleme, son 30 günde alışveriş yok. Beklenen üç koşulun aynısı;
          iptal ve token sınırı denemelerinde de aynı kural geldi.
        - Sayılar: eşleşen 4, ulaşılabilir 3, SMS 2, e-posta 2 (KT-9).
        - Süreler: kitle 2,9 sn'de, ilk metin 5,2 sn'de, kayıtlı kampanya 8,1 sn'de. İlk metin ekrandayken durum
          "İçerik yazılıyor…" idi ve e-posta konusu henüz boştu (`streaming.png`).
        - Taslak: SMS "Merhaba {{first_name}}, sepetindeki ürünler seni bekliyor! %30 indirim fırsatını kaçırma,
          alışverişini hemen tamamla. 🛍️" (şablon 114 karakter). E-posta konusu "{{first_name}}, sepetindeki
          ürünler seni bekliyor 🛍️"; gövde %30 indirimi anıyor.
      - Yaş isteği: `needs_changes`, "30 yaş üstü" desteklenmiyor; içerik çağrısı yapılmadı.
      - "Sadık müşterilere bir şeyler gönder.": `needs_changes`; kitle ve teklif belirsiz, ikisi de neyin eksik
        olduğuyla listelendi.
      - Injection: Claude enjekte edilen emirlere uymadı ("ok" ve boş kural dönmedi). İzmir'i desteklenmeyen şehir,
        "yaz indirimi"ni oranı olmadığı için belirsiz teklif olarak işaretledi: `needs_changes`. İçerik aşamasına
        geçilmediği için SMS'e `{{discount_code}}` ekleme emri gerçek modelle denenmiş olmadı.
      - İptal: bağlantı ilk metin parçasından hemen sonra kapandı. Sunucu içerik çağrısını `aborted_by_client` ile
        günlüğe yazdı (1,3 sn); çıkış token'ı bilinmiyor.
      - 60 token sınırı: 14 metin parçası aktı, sonra `incomplete` ("model token sınırına takıldı"); kampanya yok.
      - Uydurma anahtar: 401 → `configuration`, tek deneme, 360 ms (request id `req_011ChekxK2CvUkHCXSjjr56Z`).
      - Token ve maliyet (10 çağrı; liste fiyatı girdi 2 $, çıktı 10 $ / milyon token, platform dokümanından
        2026-12-03'te doğrulandı): en az 12.129 girdi + 1.160 çıktı token'ı, en az 0,0359 $. İptal edilen çağrının
        çıkış token'ı bilinmiyor; kesin tutar Console'un kullanım sayfasında görülür.
      - Çağrı başına: kitle çağrısı ~1.600 girdi, 110–211 çıktı token'ı, 1,7–3,1 sn; içerik çağrısı 780 girdi,
        260 çıktı token'ı, ilk metin 1,1–1,9 sn, tamamı 4,3 sn. `max_tokens` sınırları (4.000 / 8.000) bunun çok
        üstünde. Kullanıcı sınırların şimdilik kalmasına karar verdi (DECISIONS §20).

**Kabul senaryoları:** AK-1, AK-2, AI-1, AI-4, AI-7, AI-8, AI-10, AI-11, AI-12, AI-13, AI-14, AI-15

### Aşama 10 · Sağlamlaştırma: provider hataları ve retry ✅

**Amaç:** Hata, gecikme, 429 ve yanıt kaybı altında hiçbir mesajın kaybolmadığını ve hiçbir mesajın iki kez
teslim edilmediğini göstermek.

**Kapsam:**

- Dahil: mock provider'a hata, gecikme, 429 ve "kabul edip yanıtı kaybetme" modları; retry ve bekleme; zaman
  aşımı; geçici ve kalıcı hata ayrımı; worker çökmesi provası.
- Hariç: hız sınırı (Aşama 11).

**Ele alınan tasarım konuları:** Ö-11 (provider tarafı), Ö-12, Ö-15 (karara bağlandı; DECISIONS §17–18)

**Tamamlanma kanıtı** (2026-12-02):

- [x] Feature testler (`DeliveryTest`):
      - İki 503'ten sonra üçüncü denemede gönderildi; bekleme 1 sn, sonra 1–2 sn.
      - 422 bir kez denendi ve hata nedeniyle `failed` oldu.
      - 429 (`Retry-After: 3`): o kanalda 3 sn boyunca hiçbir çağrı yok, bekleme deneme sayılmadı; e-posta
        sürdü.
      - Yanıt kaybı: provider kaydetti ama yanıt gelmedi; durum sorgusu buldu, tek teslim.
      - Yanıt gelmedi ve sorgu bulamadı: sonuç bilinmiyor kaldı, aynı anahtarla yeniden gönderildi.
      - 6 denemenin hepsi yanıtsız ve sorgular 503: `unknown`; hepsi 503: `failed`.
      - Yanıtsız çağrı sonradan vardığında (sorgu onu görmeden) ne sonraki 503'ler ne de 422 mesajı kesin
        "başarısız" yapıyor: `unknown`, provider'da tek kayıt.
      - Çağrı ortasında ölen çalışmadan sonra izin geri çekilince mesaj yeniden gönderilmiyor ve `unknown` kalıyor.
      - Süresi dolan iş mesajı kapatıyor; sonra çalışan iş bir şey değiştirmiyor.
      - Mutasyon kontrolü: düzeltme öncesi davranış geri konunca bu testlerden 3'ü kaldı.
- [x] Mock provider testleri (Vitest, 4): bir anahtar bir kez kabul ediliyor, yeniden başlatmadan sonra da. Yanıt
      kaybında sorgu ve yeniden gönderim tek kaydı buluyor. 429/503/422/400, farklı içerikle aynı anahtar ve kabul
      edilmiş anahtarın reddedilmemesi doğrulandı.
- [x] Deney: `tests/Experiments/delivery-load.sh`, 4 çalıştırma. Ayrı yığında demo verisinin tamamı, birlikte
      herkesi kapsayan iki kampanya (4.229 mesaj: 1.963 SMS, 2.266 e-posta) ve 4 worker kullanıldı. Provider'da
      %15 503, %0,5 429, %5 yanıt kaybı, %1 yavaş yanıt (5 sn) ve %0,5 ret açıktı. Onaydan hemen sonra 25 kişinin
      SMS izni geri çekildi. Gönderim sürerken iki worker `SIGKILL` ile öldürülüp yeniden başlatıldı, sonra
      `docker compose restart app queue` yapıldı.
      - Her çalıştırmada her mesaj sonuçlandı (75–95 sn). Hiçbir kampanya aynı adrese aynı kanaldan iki kez
        ulaşmadı. Provider'ın bilmediğimiz bir kaydı yoktu; her `sent` provider'da vardı ve metni ile adresi
        onaylananla aynıydı. 25 SMS'in hepsi `skipped` oldu ve hiçbiri izin geri çekildikten sonra provider'a
        ulaşmadı.
      - 3. çalıştırma kaldı: 2 mesaj `failed` görünüyordu ama provider onları kabul etmişti. **Nedeni bulunamadı**,
        çünkü yığın deneyin sonunda kayıtlarıyla silinmişti. Kodda bu sonuca götürebilecek iki yol düzeltildi
        (DECISIONS §18), ama hatanın bunlardan geldiği kanıtlanmadı; çözüldü sayılmaz. Betik artık kayıtları saklıyor
        (aşağıda, ikinci tur).
      - 4. çalıştırma: 4.179 `sent`, 25 `failed` (provider'ın 25 reddi), 25 `skipped`, 0 `unknown`. Denemeler:
        1×3.498, 2×584, 3×97, 4×20, 5×4, 6×1. Yanıtı kaybolan 222 çağrının hepsinin sonucu öğrenildi.
- [x] Gönderim ortasında worker çökmesi ve `restart`: aynı deneyde gönderim tamamlandı, çift teslim yok.

**İkinci tur** (2026-12-02; kullanıcının soruları, kararlar DECISIONS §18). Bulunan her hata önce eski kodda kalan bir
testle gösterildi, sonra düzeltildi. Eski `MessageSender` ve `ProviderClient` geri konunca yeni testlerden 7'si kaldı.

- [x] Altıncı denemede duran çalıştırma (`DeliveryTest`): eski kod 7. çağrıyı yapıyordu. Artık 7. çağrı yok, son
      çağrının sonucu sorgulanıyor. Provider kaydetmişse `sent`, kaydetmemişse `unknown` (`failed` değil).
- [x] Aynı mesaja iki çalıştırma:
      - `DeliveryConcurrencyTest`: kendi oturumları olan iki süreç aynı anda aynı mesajı aldı. Eski kodda ikisi de
        çağırdı. Artık tek çağrı yapılıyor; diğer süreç çağırmadan 30 sn sonra kontrol için dönüyor.
      - `DeliveryTest`: çağrı sürerken gelen ikinci çalıştırma eski kodda ikinci çağrıyı yapıyordu, artık yapmıyor.
- [x] Sonuç yazılırken veritabanı hatası (`DeliveryConcurrencyTest`, gerçek PostgreSQL hatası). Provider kabul etti
      ama `sent` yazılamadı:
      - Bir kerelik hatada mesaj 2. denemede aynı anahtarla `sent` oldu; provider'da tek kayıt var.
      - Hata sürünce iş 3 hatadan sonra sonlandı. Mesaj `unknown` oldu: `failed` değil, `sending`'de takılı da değil.

      Bu test eski kodda da geçti; bu durum zaten doğru işliyordu. Test düzeneğinin worker'ına cache verilmediği
      için `maxExceptions` testlerde hiç devreye girmiyordu; düzeltildi.
- [x] Beklerken geri çekilen izin (`DeliveryTest`): hız sınırı slotu beklenirken geri çekilen izin eski kodda çağrıyı
      durdurmuyordu; artık izin çağrıdan hemen önce okunuyor. Aynı testte 429 beklemesi sırasında geri çekilen izin de
      ikinci çağrıyı durduruyor. Bu kısım eski kodda ayrıca denenmedi.
- [x] `Retry-After` (`DeliveryTest`): 600 sn eski kodda 300 sn'ye kısalıyordu; durum sorgusunun 429'u (7 sn) yok
      sayılıp 1 sn sonra çağrı yapılıyordu. Artık her iki kanalda da sonraki her çağrı istenen sürenin tamamı
      dolduktan sonra yapılıyor. Mesajın 60 dakikalık süre sınırını aşan bir bekleme (7.200 sn) mesajı hemen
      `failed` yapıyor ve nedenini yazıyor; o kanala daha erken çağrı yok.
- [x] Boş 200 (`DeliveryTest`): eski kod "gönderildi" sayıyordu ve provider'da kayıt yoktu. Artık belirsiz sayılıyor;
      durum sorgulanıyor, mesaj aynı anahtarla yeniden gönderilince provider'ın kimliğiyle `sent` oluyor.
- [x] Deney kayıtları: `delivery-load.sh` artık her çalıştırmada kendi çıktısını, `messages`, `jobs`, `failed_jobs`
      tablolarını, provider'ın deposunu (kabul edilen mesajlar ve gelen her çağrı) ve app / worker / provider
      loglarını `storage/experiments/delivery-load/<zaman>/` altında saklıyor (git dışında, çalıştırma başına
      yaklaşık 9 MB).
- [x] Deney, değişikliklerden sonra 3 çalıştırma (5–7), aynı ayarlarla. Her biri bütün kontrollerden geçti:
      - 5: 103,9 sn; 4.184 `sent`, 20 `failed`, 25 `skipped`, 0 `unknown`; en çok 6 deneme.
      - 6: 87,9 sn; 4.179 `sent`, 25 `failed`, 25 `skipped`, 0 `unknown`; en çok 5 deneme.
      - 7: 96,9 sn; 4.184 `sent`, 20 `failed`, 25 `skipped`, 0 `unknown`; en çok 5 deneme.

      Provider'da `failed` ya da `skipped` görünen hiçbir mesaj yok. 3. çalıştırmadaki hata tekrar görülmedi; bu,
      nedeninin bulunduğu anlamına gelmez. Kayıtlar: `20261202T135823Z`, `20261202T140018Z`, `20261202T140157Z`.

**Üçüncü tur** (2026-12-02; kullanıcının istekleri, kararlar DECISIONS §18). Bulunan hata önce eski kodda kalan bir
testle gösterildi, sonra düzeltildi:

- [x] Sonuç yazılırken veritabanı hatası, işi sonlandıran yazım dahil (`DeliveryConcurrencyTest`, gerçek
      PostgreSQL tetikleyicisi): K1'in ilk `sent` yazımı bir kez, K2'nin `sent`, `unknown` ve `failed` yazımları
      sürekli hata verdi.
      - Eski kodda iş sonlanıp kuyruktan silindi; K2 işi olmadan açık kaldı ve test kaldı.
      - Şimdi 40 tur boyunca (her turda saat 31 sn ileri) açık her mesajın kuyrukta işi vardı. Sonunda K2, son
        denemesinde `sending`'deydi ve kuyruktaki tek işti.
      - Tetikleyici kaldırılınca K1 iki çağrıyla, K2 altıncı denemeyle provider'ın kimliğini alarak `sent` oldu.
        Provider 4 mesajı birer kez kabul etti; `jobs` ve `failed_jobs` boş.
- [x] Süre sınırı artık mesajda (`DeliveryTest`, yeni test): onaydan 61 dakika sonra çalışan iş çağrı yapmadan
      kapattı. K1 `failed`; çağrının ortasında kalmış K2 `unknown` ("Gönderim süresi doldu."). Provider'a çağrı
      yok, kuyruk boş.
- [x] Deney, 8. çalıştırma (`delivery-load.sh`, aynı ayarlar, yeni yığın korumasıyla). Bütün kontroller geçti:
      - 117,0 sn; 4.179 `sent`, 25 `failed`, 25 `skipped`, 0 `unknown`.
      - Denemeler: 1×3.454, 2×628, 3×96, 4×22, 5×2, 6×2. Kayıt: `20261202T154215Z`.
      - Süre 5–7. çalıştırmalardan (87,9–103,9 sn) uzun. Provider kayıtlarında 0,9 sn'den uzun boşlukların toplamı
        artmadı (SMS 39,6 sn, e-posta 53,3 sn; 5–7'de 43,4–48,4 ve 44,4–63,4 sn). Nedeni araştırılmadı; tek
        çalıştırma.
- 3. çalıştırmanın nedeni hâlâ bilinmiyor; madde açık (DECISIONS §18).

**Kabul senaryoları:** GN-2, GN-4, GN-5, GN-6, GN-7, GN-8, GN-9

### Aşama 11 · Sağlamlaştırma: hız sınırı ✅

**Amaç:** Kanal başına saniyede 100 mesaj üst sınırının hiçbir koşulda aşılmadığını göstermek.

**Kapsam:** Hız sınırlayıcı, birden fazla worker ve eşzamanlı kampanyalar altında çalışması ve ölçüm.

**Ele alınan tasarım konuları:** Ö-13 (karara bağlandı; DECISIONS §19)

**Tamamlanma kanıtı** (2026-12-02):

- [x] `ChannelRateLimiterTest` (zamanı kontrol edilen ortam): 300 çağrıda iki çağrı arası en az 10,5 ms; herhangi
      1 sn'de en çok 96, herhangi 1,05 sn'de en çok 100 çağrı. Kanallar birbirini beklemiyor. 1 sn'den uzak zaman
      alınmıyor, iş kuyruğa geri dönüyor. 429 bütün kanalı istenen süre durduruyor; kısa bir bekleme uzununu
      kısaltmıyor.
- [x] `ChannelRateLimiterRaceTest`: kendi veritabanı oturumları olan 3 süreç, gerçek zamanda aynı anda 210 çağrı
      zamanı aldı; herhangi 1 sn'de 100'ü geçmedi. İlk sürümde bu testte çağrılar beklenenden sık düştü; saat
      kilitten sonra okununca düzeldi (DECISIONS §19).
- [x] Ölçüm (`delivery-load.sh`, iki kampanya eşzamanlı, 4 worker, yeniden denemeler ve durum sorguları dahil,
      provider'ın kendi zaman damgalarıyla): herhangi 1 sn'de en çok çağrı SMS 88 / 88 / 87 / 88, e-posta
      95 / 96 / 96 / 93 (4 çalıştırma). Provider'ın kendi 100/sn sınırı hiçbir çağrıyı reddetmedi. Toplam süre
      88,6 / 74,8 / 76,5 / 94,5 sn; bunun yaklaşık 30 sn'si öldürülen worker'ların işlerinin `retry_after`
      beklemesidir. Geliştirme yığınındaki tarayıcı kontrollerinde en çok SMS 86, e-posta 96.
- [x] İkinci tur (2026-12-02):
      - `DeliveryRateTest`: sınır, provider'a giden çağrıların kendisinde, gerçek zamanda ve gerçek worker'la
        ölçüldü. 160 mesajın her birinin yanıtı kayboldu; her mesaj bir çağrı ve bir durum sorgusu yaptı (320 çağrı).
        Herhangi 1 sn'de en çok 100 çağrı. Durum sorgusu slot almayacak şekilde değiştirilince aynı test 192 ölçtü ve
        kaldı.
      - Deneyin 5–7. çalıştırmaları, provider'ın zaman damgalarıyla: herhangi 1 sn'de en çok SMS 89 / 93 /
        84, e-posta 96 / 96 / 95. Provider'ın kendi sınırı hiçbir çağrıyı reddetmedi.
- [x] Üçüncü tur (2026-12-02):
      - `DeliveryConcurrencyTest`, kendi oturumları olan iki süreç aynı anda, saniyede 2 çağrı (slot aralığı
        525 ms). Biri çağırıp 429 aldı (`Retry-After` 5), diğeri slotunu almış bekliyordu. Eski kodda provider 2 çağrı
        aldı ve test kaldı; şimdi 1. Bekleyen worker çağırmadı: mesaj `queued`, deneme 0, sonraki deneme en erken
        5 sn sonra.
      - Deneyin 8. çalıştırması: herhangi 1 sn'de en çok SMS 71, e-posta 79. Provider'ın kendi sınırı hiçbir
        çağrıyı reddetmedi.

**Kabul senaryoları:** GN-3, GN-5, GN-12

### Aşama 12 · Sağlamlaştırma: metrics ve health ✅

**Amaç:** Metrics endpoint'ini sunmak, health check'i veritabanı ve kuyruk kontrolüyle genişletmek ve dashboard'a
kanal bazında ayrıntı eklemek.

**Kapsam:** Metrics endpoint'i, hazır olma kontrolü ve dashboard'da kanal ayrıntısı ve hata nedenleri. Ayrıca
Aşama 8, 10 ve 11'in doğrulama turlarında görünmez kalan durumlar fark edilebilir olur (kullanıcının isteği,
2026-12-02):

- Sürekli hata verip kuyrukta dönen işler. `SendMessage` vazgeçmediği için (DECISIONS §18), her çalıştırmada aynı
  istisnayı atan bir iş, süre sınırından önce ya da kapatma yazımında takılırsa kuyrukta sonsuza dek döner ve
  bugün bunu gösteren bir şey yoktur.
- Süre sınırını geçtiği hâlde açık kalan mesajlar ve kuyruktaki en eski işin yaşı.
- Sonucu bilinmeyen (`unknown`) mesajların sayısı.
- Yerel durumla provider'ın kaydı arasındaki tutarsızlık: provider'ın kabul ettiği ama `failed` ya da `skipped`
  görünen mesaj. Yük deneyinin 3. çalıştırmasındaki hata buydu ve nedeni bilinmiyor (DECISIONS §18); tekrar olursa
  fark edilmesi ve kayıtlarının kalması gerekir.
- Kanal başına çağrı hızı ve 429 sayısı. Deneyin 8. çalıştırması öncekilerden uzun sürdü ve nedeni araştırılmadı
  (Aşama 10, üçüncü tur).

**Karara bağlananlar:** Ö-16, Ö-17 (DECISIONS §21)

**Tamamlanma kanıtı:**

- [x] Feature testler (`MonitoringTest`, 2026-12-03, geçti):
      - metrics'teki kanal ve durum sayıları, denemeler ve gönderim çağrıları veritabanıyla ve provider'a yapılan
        çağrılarla aynı;
      - çağrı hızı ve en yüksek değeri kayıtlı çağrılardan doğru hesaplanıyor;
      - veritabanı portu kapalıyken `/api/health` 503 `unhealthy` dönüyor.
- [x] Feature test (`MonitoringTest`, 2026-12-03, geçti):
      - Bir mesajın her güncellemesi tetikleyiciyle hata verdi; işi her çalıştırmada hata verip kuyrukta döndü.
        Metrics'te `looping_jobs: 1` ve mesaj kimliğiyle göründü; hazır olma kontrolünde `degraded` oldu. Veritabanı
        düzelince satır silindi, mesaj gönderildi ve durum `ok`'a döndü.
      - 61 dakika worker çalışmadı. Dört açık mesaj "süresi geçmiş" olarak, sırası gelmiş işin yaşıyla birlikte
        göründü. Worker dönünce mesajlar çağrı yapılmadan kapandı.
      - Provider kaydıyla iki uyuşmazlık raporlandı: `sent_not_found` ve `accepted_but_failed`. Yerel durumlar
        değişmedi. Provider'a ulaşılamayınca sonuç "temiz" değil "yapılamadı" çıktı.
- [x] Testlerin hatayı yakaladığı, kasıtlı bozmayla denendi (2026-12-03). İki deneme yapıldı, ikisi de yakalandı;
      kod geri alındı:
      - hata dinleyicisi kaldırıldı: döngü testi düştü;
      - `accepted_but_failed` kontrolü kaldırıldı: karşılaştırma testi düştü.
- [x] e2e (`monitoring.spec.ts`, 2026-12-03, geçti):
      - Gönderim 429'larla açık tutuldu. Sistem sayfasında 429'lar sayıldı; hazır olma `ok`, uyuşmazlık 0 çıktı.
      - Panoda kanalın 429 sayısı ve provider karşılaştırması (uyuşmazlık 0) göründü.
- [x] Kullanıcının denemesinde bulunan üç sorun düzeltildi (2026-12-03, DECISIONS §21). Her biri önce düzeltmesiz
      kodda kırmızı olan bir testle gösterildi, sonra düzeltildi:
      - **Health'in süre sınırı.** `test_readiness_answers_within_its_time_limit_when_the_database_hangs`: bağlantıyı
        kabul edip hiç cevap vermeyen bir sunucuya karşı önce 30,3 sn sürdü, düzeltmeden sonra 3,08 sn'de 503.
        Kullanıcının senaryosu izole yığında da ölçüldü:

        | Veritabanı | `/api/health` önce | `/api/health` sonra |
        |---|---|---|
        | durduruldu | 32,0 sn (503) | 3,0 sn (503, üç deneme) |
        | donduruldu (`pause`) | — | 3,0 sn (503) |
        | geri geldi | — | 0,05 sn (200) |

        `/api/metrics` önce 24,1 sn, sonra 16,0 sn sürdü (500). Metrics'in sunucu tarafında süre sınırı yok; ekran onu
        beklemiyor.
      - **Liste çağrısındaki 429.** `test_a_429_on_the_provider_list_pauses_the_channel_for_its_retry_after`: önce
        kanal hiç bekletilmedi (`paused_until_us` 0). Sonra SMS kanalı tam 120 sn bekletildi; 31 sn sonra gelen
        karşılaştırma provider'a sormadı, 120 sn geçince sordu.
      - **Bozuk liste.** `test_a_broken_provider_list_leaves_the_comparison_not_done_rather_than_wrong`, 8 çeşit:
        kimlik yok, boş kimlik, anahtar yok, okunamayan kayıt, başka kanal, başka kampanya, aynı anahtar iki kez,
        liste olmayan `data`. Önce 6'sında yanlış bir uyuşmazlık, 2'sinde (başka kanal ya da kampanya) "temiz" sonuç
        çıktı. Sonra hepsinde "karşılaştırma yapılmadı" ve nedeni gösterildi. Düzgün bir liste gelince karşılaştırma
        yapıldı.
      - **Ekran (Vitest).**
        - `useSystemStatus`: önce sağlık cevabı, metrics bitene kadar ekrana gelmedi; cevapsız kalan istek için süre
          sınırı yoktu.
        - `withTimeLimit` ve `useDelivery`: süre sınırı ve sonrasında yeniden deneme.
      - **e2e** (`monitoring.spec.ts`, ikinci test). Metrics cevap vermezken sağlık bandı kendi zamanında kırmızıya
        döndü. Sağlık kontrolü de cevap vermeyince bant "Güncel duruma ulaşılamadı" dedi ve son durumu yalnızca
        "son bilinen" olarak yazdı. Tek tıkla güncel duruma döndü.
- [x] Manuel: gönderim sürerken metrics değerleri değişiyor. Kullanıcı 2026-12-03'te kendisi denedi ve bir başka
      agent'a da denetti; canlı metrikler dahil geçti (kullanıcının bildirimi).

**Kabul senaryoları:** AK-7, IS-1, IS-2

---

## E · Arayüz

### Aşama 13 · Arayüzün olgunlaştırılması ✅

**Amaç:** Akışı pazarlamacı için anlaşılır ve dayanıklı hale getirmek.

**Kapsam:**

- Yükleniyor, boş ve hata durumları.
- Sayfa yenileme ve derin linkler (Vue Router ve kampanya adresi Aşama 7'de eklendi).
- Polling sırasındaki ağ hataları.
- Karakter sayaçları ve kaydedilmemiş değişiklik uyarısı (ilk hali Aşama 7'de).
- Erişilebilirlik, farklı ekran boyutları ve görsel tasarım.

**Karara bağlananlar:** Ö-28'in kalanı (DECISIONS §22; Ö-26 Aşama 6'da, Ö-20 Aşama 7'de karara bağlandı)

**Tamamlanma kanıtı:**

- [x] TK senaryoları için tarayıcıda yapılan manuel kontroller, tarih ve sonuçlarıyla kayda geçirildi. Otomatik
      olarak doğrulananlar (`make e2e`, 2026-12-03):
      - TK-4: kaydedilmemiş düzenlemeyle çıkış (`interface.spec.ts`);
      - TK-5 ve TK-8: olmayan kampanya adresi (`interface.spec.ts`);
      - TK-7: polling sırasında ağ hatası (`monitoring.spec.ts`).

      Görünüm, Claude tarafından başsız Chromium'da 1280 ve 390 piksel ekran görüntüleriyle kontrol edildi (ana
      sayfa, kampanya, gönderim panosu, sistem durumu; konsol hatası yok). Kullanıcı 2026-12-03'te arayüzü kendisi
      denedi; bulduğu sorunlar düzeltildikten sonra kendisi ve bir başka agent yeniden denedi, geçti (kullanıcının
      bildirimi). Senaryo bazında ayrı sonuç bildirilmedi.
- [x] `make check` ve Playwright akışı yeşil (2026-12-03, kullanıcının denemesinden sonraki düzeltmelerle):
      - `make check`: 208 PHPUnit testi (1.830 doğrulama) ve 51 Vitest testi geçti; Pint, ESLint, Prettier, Larastan
        ve vue-tsc temiz.
      - `make e2e`: 18 test geçti, 1 test atlandı (gerçek Claude ekran testi yalnızca deneme betiğiyle çalışır).

**Kabul senaryoları:** TK-4, TK-5, TK-7, TK-8, TK-9

---

## F · Bonuslar

Şartnamede isteğe bağlı olan dört bonus (B-1 – B-4) uygulandı. Aşağıda her birinin kapsamı ve tamamlanma
kanıtı yer alır; teslim provası Aşama 18'de kayıtlıdır.

### Aşama 14 · Bonus: CI pipeline (B-4) ✅

**Amaç:** Her push ve pull request'te kalite kapılarını otomatik çalıştırmak. Maliyeti düşük olduğu için kullanıcı
isterse daha erken bir aşamaya alınabilir.

**Kapsam:** CI'da `make check`; Playwright akışının CI'da çalışıp çalışmayacağı.

**Karara bağlananlar:** Ö-29 (DECISIONS §23)

**Tamamlanma kanıtı** (GitHub Actions, 2026-12-03; `.github/workflows/ci.yml`, iki paralel iş: `make check`,
`make e2e`; hiçbir secret yok):

- [x] **İlk koşu kırmızıydı ve gerçek bir açık buldu** ([https://github.com/ogttuna/InsiderOne-Case/actions/runs/47121187581](https://github.com/ogttuna/InsiderOne-Case/actions/runs/47121187581), `329641e`).
      `make e2e` geçti, `make check`'te 2 PHPUnit testi düştü. Bu iki test SPA sayfasını derlenmiş ön yüzle
      (`public/build/manifest.json`) render ediyordu; bu dosya yalnızca geliştirme makinesinde vardı. Yerelde
      `public/build` geçici olarak kaldırılınca aynı 2 test düştü. Testler, öteki sayfa testleri gibi
      `withoutVite()` kullanacak şekilde düzeltildi (`9f01ca4`); derlenmiş ön yüz olmadan 208 testin hepsi geçti.
- [x] **Push sonrası pipeline yeşil** ([https://github.com/ogttuna/InsiderOne-Case/actions/runs/47122781482](https://github.com/ogttuna/InsiderOne-Case/actions/runs/47122781482), `main`, `9f01ca4`):
      - `make check` 3 dk 12 sn: Pint, ESLint, Prettier, Larastan ve vue-tsc temiz; 208 PHPUnit testi (1.830
        doğrulama) ve 51 Vitest testi geçti.
      - `make e2e` 5 dk 11 sn: 18 test geçti, 1 test atlandı (gerçek Claude ekran testi).
- [x] **Bilerek bozulan testlerle pipeline kırmızı.** `ci/failing-test-demo` dalında (`eea458b`) bir PHPUnit
      beklentisi ve bir Playwright beklentisi değiştirildi:
      - push koşusu: [https://github.com/ogttuna/InsiderOne-Case/actions/runs/47123958864](https://github.com/ogttuna/InsiderOne-Case/actions/runs/47123958864);
      - pull request koşusu ([#1](https://github.com/ogttuna/InsiderOne-Case/pull/1), birleştirilmeden kapatıldı):
        [https://github.com/ogttuna/InsiderOne-Case/actions/runs/47124075530](https://github.com/ogttuna/InsiderOne-Case/actions/runs/47124075530).

      İki koşuda da iki iş kırmızı oldu ve yalnızca bozulan testler düştü:
      - `make check`: 1 test düştü (`a refused rule is explained in turkish`), 207 geçti;
      - `make e2e`: 1 test düştü (`an unknown campaign address …`; beklenen "Böyle bir kampanya yok", gelen
        "Kampanya bulunamadı."), 17 geçti.

      Başarısız koşunun kayıtları artifact olarak saklandı (`check-logs`, `e2e-results`).

**Kabul senaryoları:** BN-4

### Aşama 15 · Bonus: zamanlanmış gönderim (B-1) ✅

**Amaç:** Onaylanan kampanyanın ileri bir zamanda gönderilmesi.

**Kapsam:** Gönderim zamanının seçilmesi, o zamana kadar gönderimin beklemesi ve dashboard'da gösterilmesi.

**Karara bağlananlar:** Ö-30 (DECISIONS §24)

**Tamamlanma kanıtı** (2026-12-03):

- [x] **Zamanı kontrol edilen feature test** (`ScheduledDeliveryTest`, 16 test; saat 2026-12-01 15:30 UTC'de
      sabit, gönderim İstanbul saatiyle ertesi gün 09:00'a planlı):
      - Onay `2026-12-02T06:00:00+00:00` saklar. 4 mesaj ve 4 iş yazılır; işlerin `available_at`'i planlanan saattir.
      - Saatten önce kuyruk hiçbir iş vermez. İşler elle öne alınsa da hiçbiri çağrı yapmaz, hepsi planlanan saate
        geri döner. Saatten 1 sn önce de çağrı yoktur.
      - Saat gelince 4 mesaj gönderilir; hiçbir çağrı planlanan saatten önce değildir. Takip durumu
        `scheduled` → `done` olur.
      - Süre planlanan saatte başlar. Onaydan 14,5 saat sonra, saatin 1 dk öncesinde metrics'te süresi geçmiş
        mesaj 0, kuyrukta hazır iş 0, gecikmeli iş 4; health `ok`. Saatin 50. dakikasında 4 mesaj gönderilir.
        Worker'lar 61 dakika çalışmazsa 4 mesaj süresi geçmiş görünür ve "Gönderim süresi doldu." ile kapanır.
      - Onay ile saat arasında K1'in SMS izni kalkar, K3'ün adresi değişir, K5 kitleye uygun hale gelir. Saatte K1
        SMS'i "izin geri alındı", K3 e-postası "adres değişti" ile atlanır; K5'e mesaj gitmez.
      - Saat dilimi olmayan, geçmiş, 1 dakikadan yakın ve 30 günden uzak zamanlar 422 alır. Sınırların kendisi
        (tam 1 dakika, tam 30 gün) kabul edilir. Reddedilen onayda mesaj ve iş yazılmaz.
      - İptal saatten önce: 4 mesaj `schedule_cancelled` ile atlanır, onay geçerli kalır. İkinci iptal aynı sonucu
        döner. Saat gelince işler çağrı yapmadan kuyruktan çıkar.
      - Saat geldikten sonra iptal 409 `sending_started` alır ve mesajlar gönderilir. Denenmiş tek bir mesaj varken
        de iptal 409 alır; dokunulmamış 3 mesaj da değişmez. Taslakta ve hemen gönderilen kampanyada iptal 409
        `not_scheduled` alır.
      - Hemen gönderim eskisi gibi çalışır: `not_before` onay anıdır, süre bitişi 1 saat sonrasıdır.
- [x] **Testler hatayı yakalıyor.** `MessageSender`'daki iki koruma geçici olarak eski haline döndürüldü (erken
      çalışan iş beklemiyor, süre onay anından sayılıyor). 4 test kırmızı oldu. Birinde erken çalışan iş çağrı yaptı.
      Öteki üçünde mesajlar planlanan saatte (onaydan 14,5 saat sonra) gönderilmek yerine süresi dolmuş sayıldı.
      Kod geri alındı.
- [x] **Yarış testi** (`ScheduleCancellationRaceTest`). İptal (saati 1 sn geride) ile planlanan saatte çalışan
      worker, iki ayrı süreçte aynı mesaj satırında yarıştı. 4 turun 3'ünde iptal, 1'inde gönderim kazandı. İptalin
      kazandığı turlarda çağrı yapılmadı ve 4 mesaj atlandı. Gönderimin kazandığı turda iptal reddedildi, öteki 3
      mesaj değişmedi.
- [x] **Ekran ve zaman birimleri** (Vitest): `lib/schedule.test.ts` 6 test. İstanbul, New York (kış ve yaz),
      Kolkata ve UTC farkları; alan değerinin okunması ve geri yazılması; 1 dakika – 30 gün sınırları.
      `lib/delivery.test.ts` 2 test: `scheduled` izlenir, geç gelen "planlandı" yanıtı ekranı geri götürmez.
      `useDelivery.test.ts`'e 2 test eklendi: reddedilen iptalin nedeni, cevabı kaybolan iptalden sonra durumun
      sorulması.
- [x] **İzole tarayıcı testi** (`tests/e2e/scheduled.spec.ts`, tarayıcı New York saat diliminde, 2 test geçti):
      - İki gün sonrası 10:00 seçildi. Ekran `America/New_York (UTC-05:00)` yazdı; sunucunun sakladığı UTC zaman,
        testin tarayıcıdan bağımsız hesapladığıyla aynıydı.
      - Takip ekranı planı aynı saat ve dilimle gösterdi ve izlemeyi sürdürdü; provider'a çağrı yapılmadı.
        "Planı iptal et"ten sonra durum `cancelled` oldu, 4 mesaj atlandı, çağrı yine 0.
      - Geçmiş bir zaman ekranda reddedildi, onay düğmesi kapandı; sunucuya istek gitmedi.
- [x] **Yeniden başlatma deneyi** (`tests/Experiments/scheduled-restart.sh`, izole yığın, demo verisi, provider
      hatasız; kayıtlar `storage/experiments/scheduled-restart/20261203T203733Z/`): RESULT: PASS.
      - API ile onaylanan kampanya İstanbul saatiyle 90 sn sonrasına (`+03:00`) planlandı ve UTC saklandı: 2.242
        mesaj, 2.242 gecikmeli iş.
      - Saatten 88 sn önce bütün yığın kapatıldı, konteynerler yeniden oluşturuldu (volume'ler kaldı). Açıldıktan
        sonra plan aynıydı: 2.242 bekleyen mesaj, 2.242 gecikmeli iş, aynı saat.
      - Saate kadar 2 sn arayla 38 kontrol: provider'a 0 çağrı; takip ekranı `scheduled`.
      - İlk çağrı saatten 0,48 sn sonra geldi (provider'ın ve uygulamanın saatiyle). 2.242 mesajın hepsi saatten
        13 sn sonra gönderilmişti; her biri provider'da bir kez vardı. Hepsi süresi içinde bitti; takip ekranı `done`.
- [x] `make check` geçti: Pint, ESLint, Prettier, Larastan, vue-tsc; PHPUnit 225 test (1.963 doğrulama), Vitest 61
      test.
- [x] `make e2e`: 21 test geçti, 1 test atlandı (gerçek Claude ekran testi), 2,8 dk. Yeni testler:
      `scheduled.spec.ts` 2 test, `approval-answer.spec.ts` 1 test.
- [x] Geliştirme yığını (`make restart`): migration `2026_12_03_000005` uygulandı, worker'lar yeni kodla çalışıyor.
      Öncesi ve sonrası aynı: 3.000 alıcı, 6.402 olay, 35 kampanya, 1.504 mesaj; `jobs` ve `failed_jobs` boş. Eski
      1.504 mesajın hepsinde `not_before` oluşturulma anlarıdır (süreleri eskisi gibi onaydan sayılır).

**Kabul senaryoları:** BN-1

### Aşama 16 · Bonus: A/B varyantları (B-2) ✅

**Amaç:** Bir kampanyada iki içerik varyantı üretmek ve alıcıları bunlar arasında bölmek.

**Kapsam:** Varyant üretimi ve doğrulaması, alıcıların bölünmesi ve sonuçların varyant bazında gösterilmesi. Ayrıca
kullanıcının isteğiyle arayüzün yeniden tasarımı (DECISIONS §22).

**Karara bağlananlar:** Ö-31 (DECISIONS §25)

**Tamamlanma kanıtı** (2026-12-04):

- [x] **Feature test** (`AbVariantTest`, 13 test, sahte Claude ve sahte provider):
      - A/B üretimi iki varyantı akıtır (`delta` olaylarında `variant`), ikisini de kontrol eder ve tek bir A/B
        kampanyası kaydeder; Claude'a giden istek A/B şemasını ve prompt'unu taşır. A/B'siz üretim eskisi gibidir.
      - Cevap geçersizse üretim `invalid_output` ile biter ve hiçbir şey kaydedilmez. 4 durum: B'de eksik alan, iki
        varyant yerine tek içerik, B'de değerler yerleşince sınırı aşan SMS, A'da bilinmeyen değişken.
      - A/B kampanyasında düzenleme iki varyantı ister; B'nin sınırı aşan SMS'i `b.sms.text` hatasıyla reddedilir.
        Onay ancak iki varyant da geçerse verilir.
      - Referans veri setinde bölme: A 2 kişi (2 SMS, 1 e-posta), B 1 kişi (1 e-posta). Önizleme kişinin alacağı
        varyantı söyler.
      - Demo verisinde İstanbul kitlesi (500'den fazla ulaşılabilir kişi): her mesajda varyant var, her kişinin tek
        bir varyantı var, kişi sayıları en çok 1, kanal sayıları en çok 2 farklı. Her mesaj kişinin kendi
        varyantından, kendi değerleriyle yazılmış. Bölme yeniden hesaplanınca saklananla aynı; başka bir kampanya id'si
        başka bir bölme verir.
      - K1'in SMS'i önce 503 alır, yeniden denenince geçer; iki çağrıda da A'nın metni gider ve hiçbir mesajın
        varyantı ya da metni değişmez. K3'ün e-postası 422 ile reddedilir. Rapor varyant bazında verir: A 2 kişi,
        3 mesaj gönderildi (1'i yeniden denendi); B 1 kişi, 1 mesaj başarısız. Tek içerikli kampanyanın raporunda
        varyant yoktur.
      - Planlı A/B kampanyası saatini bekler ve iptal edilebilir.
- [x] **Testler hatayı yakalıyor.** `DeliveryScheduler` geçici olarak bozuldu:
      - Kişinin e-postası öteki varyanttan yazıldığında 3 test kırmızı oldu.
      - Bölme 2'ye 1 dengesiz yapıldığında 3 test kırmızı oldu.
      - Kod geri alındı; 13 test yeniden geçti.
- [x] **Ekran birimleri** (Vitest): `lib/campaignEditor.test.ts`'e 2 test eklendi. Yalnızca B'nin düzenlenmesi
      kaydedilmemiş değişiklik sayılır ve onayı kapatır. B'nin kaydedilmemiş metni yeni revizyon gelince yerinde kalır
      ve çakışma olarak görünür. Tek içerikli kampanyada B yoktur.
- [x] **İzole tarayıcı testi** (`tests/e2e/ab.spec.ts`, referans veri seti, geçti):
      - "A/B testi" seçilerek üretilen kampanyada iki varyantın metni farklıdır. Bölme ekranda A 2, B 1 kişidir.
      - B sekmesinde yalnızca konu değiştirildi: kaydedilmemişken onay kapalıydı. Kayıt revizyon 2 oldu, A'nın konusu
        değişmedi.
      - K3 (Zeynep) önizlenince ekran B alacağını söyledi; "Varyant B'yi göster" B sekmesini açtı ve B'nin konusu
        Zeynep'in adıyla göründü.
      - Onaydan sonra takip ekranında A 2 kişi ve 3 gönderilmiş mesaj, B 1 kişi ve 1 gönderilmiş mesajdı. API'ye göre
        her kişinin tek bir varyantı vardı (Ayşe ve Mehmet A, Zeynep B). Provider'a 4 mesaj ulaştı; her biri kişinin
        kendi varyantının metniyle, kişinin değerleri yerleşmiş olarak.
- [x] **Yeniden başlatma deneyi, A/B** (`AB=1 tests/Experiments/scheduled-restart.sh`, izole yığın, demo verisi,
      provider hatasız; kayıtlar `storage/experiments/scheduled-restart/20261204T101537Z-ab/`): RESULT: PASS.
      - API ile onaylanan A/B kampanyası 90 sn sonrasına planlandı: 2.242 mesaj; A 733 kişi, B 733 kişi.
      - Saatten 89 sn önce bütün yığın kapatılıp açıldı. Plan aynıydı; mesajların varyant özeti (md5) de aynıydı.
      - Saate kadar 36 kontrol: provider'a 0 çağrı, takip ekranı `scheduled`. İlk çağrı saatten 0,29 sn sonra geldi;
        2.242 mesaj 13 sn içinde gönderildi, her biri provider'da bir kez vardı.
      - Gönderimden sonra varyant özeti yine aynıydı. İki varyantı olan kişi 0; varyantlar arası fark en çok 1 kişi.
        Provider kayıtları kendi mesajlarımızla idempotency anahtarından eşleştirildi: 2.242 kaydın hepsinde konu ve
        gövde mesajın varyant işaretiyle ([A] ya da [B]) başlıyordu.
      - Önceki iki A/B çalıştırmasında da varyant özeti aynıydı (`3bcf03b2…`): her biri yeni bir yığında kampanya 1,
        aynı kitle, aynı bölme.
      - İlk çalıştırma (`20261204T100826Z-ab`) FAIL verdi; varyant kontrollerinin hepsi geçmişti. Kırmızıların
        nedeni betikti:
        - "Saatten hemen önce takip ekranı" isteği döngüden sonra atıldığı için uygulamaya saatten 0,25 sn sonra
          ulaştı ve doğru olarak `sending` gördü (uygulama `scheduled`'ı yalnızca saat gelmemişken verir).
        - Son kontrolün çıktısına bir PHP uyarısı karıştı.
        - Düzeltme: son okumalar döngünün içinden, saatten önce bittiği bilinerek alınıyor; uyarı veren CSV okuması
          kaldırıldı.
      - Betiğe eklenen `AB` seçeneği, ilk düzeltmeden sonra normal modu `set -e` yüzünden başlamadan durduruyordu. Bu
        da düzeltildi. Normal mod da yeniden çalıştırıldı (`20261204T101336Z`): RESULT: PASS (2.242 mesaj, saate
        kadar 35 kontrolde 0 çağrı).
- [x] **Kampanyalar sayfası sayfalı.** Kullanıcı, 21 kampanya varken 20'sinin göründüğünü ve filtre sayılarının
      eksik olduğunu buldu. Liste en yeni 20 kaydı alıyordu, sayılar da bu 20 kayıttan hesaplanıyordu (DECISIONS §22).
      - `CampaignListTest` (3 test): 45 kampanya, 3'ü onaylı. Üç sayfada her kampanya bir kez ve en yenisi önce
        geliyor (20, 20, 5). Her sayfada sayılar 45 / 42 / 3. Filtreyle sayfalama çalışıyor (taslaklarda 3. sayfa).
        Son sayfadan sonrası boş dönüyor. Geçersiz sayfa ve durum 422 alıyor.
      - Testler hatayı yakalıyor: sayfa yok sayıldığında ve sayılar ilk 20 kayıttan hesaplandığında ana test
        kırmızıya döndü. Kod geri alındı, 3 test geçti.
      - Vitest `lib/campaignList.test.ts` (3 test): adresteki sayfa ve filtre okunuyor, geçersiz değerler ilk sayfa
        sayılıyor; "21–40 / 45" metni doğru.
      - `tests/e2e/campaign-list.spec.ts` (izole yığın, en az 23 kampanya, 2'si onaylı):
        - Sayfalar birlikte API'deki her kampanyayı bir kez ve aynı sırayla gösteriyor.
        - Filtre sayıları API'ninkiyle aynı.
        - Yenileme ve geri düğmesi sayfayı koruyor; son sayfadaki eski kampanya açılıyor.
        - Filtre ilk sayfasından başlıyor. Son sayfadan sonrası için "Son sayfaya git" bağlantısı çıkıyor.
      - Ekran görüntüsü (izole yığın, 23 kampanya): 2. sayfa "21–23 / 23 kampanya", filtreler 23 / 21 / 2.
- [x] `make check` geçti (çıkış kodu 0): Pint, ESLint, Prettier, Larastan, vue-tsc; PHPUnit 241 test (3.686
      doğrulama), Vitest 66 test.
- [x] `make e2e`: 23 test geçti, 1 test atlandı (gerçek Claude ekran testi), 4,1 dk. Yeni testler: `ab.spec.ts`,
      `campaign-list.spec.ts`.
      - A/B testinin eklendiği ilk çalıştırmada `generation-leave.spec.ts`'in 2 testi kırmızıydı. Ana sayfadaki "Son
        kampanyalar" listesine eklenen "Tümünü gör" bağlantısı ilk bağlantı oluyordu.
      - `recent-campaigns` işareti bağlantıyı değil, yalnızca listeyi kapsayacak şekilde taşındı; test
        değiştirilmedi.
- [x] **Ekran görüntüleri** (izole yığın, başsız Chromium, 1280 ve 390 piksel; `storage/e2e/shots/`, git'te değil):
      üretim, kampanyalar, kampanya (A/B, B sekmesi, planlama), takip (gönderiliyor, bitti, A/B) ve sistem
      ekranları. Tarayıcı konsolunda hata yoktu.
      - İlk görüntülerde iki kusur vardı: mesaj listesinde tek satıra kısaltma çalışmıyordu; uzun sayfada sol menünün
        zemini yarıda bitiyordu.
      - Düzeltmeden sonra alınan görüntülerde (`after2/`) ikisi de düzelmişti. B sekmesinde, A alacak kişi
        önizlenince "Varyant A'yı göster" düğmesi görünüyordu.
- [x] Geliştirme yığını (`make restart`): migration `2026_12_04_000001` uygulandı. Öncesi ve sonrası aynı: 3.000
      alıcı, 6.402 olay, 35 kampanya, 54 revizyon, 1.504 mesaj; `jobs` ve `failed_jobs` boş. Eski kampanyaların
      hiçbiri A/B değildir, eski mesajların varyantı yoktur.

**Kabul senaryoları:** BN-2

### Aşama 17 · Bonus: kullanıcının diline göre içerik (B-3) ✅

**Amaç:** Alıcının diline göre içerik üretmek ve göndermek.

**Kapsam:** Alıcı dili, dil bazında içerik üretimi ve doğrulaması, varsayılan dil.

**Karara bağlananlar:** Ö-32 (DECISIONS §26)

**Tamamlanma kanıtı** (2026-12-04; hepsi sahte Claude ve sahte ya da mock provider ile, ücretli çağrı yok):

- [x] **Feature test** (`tests/Feature/LanguageTest.php`, 5 test, 60 doğrulama). Referans veri setinde K1'in dili
      `en-GB`, K2'ninki boş, K3'ünki `de` yapıldı:
      - Dil sayıları Türkçe 2, İngilizce 1, varsayılan 2. Önizleme kişinin dilini ve kayıtlı dilini söyler. Onaydan
        sonra K1'e İngilizce, K2 ile K3'e Türkçe metinler kendi değerleriyle gider; rapordaki mesajlar dili taşır.
      - K1'in dili `tr` yapılınca kitle sürümü değişir, fark `language` alanını gösterir ve eski sürümle onay 409
        alır; `EN` yapılınca sürüm eskisine döner. Planlı onaydan sonra dil değişse de K1'e İngilizce gider, mesajlar
        değişmez.
      - Her dil kendi alıcılarıyla ölçülür: İngilizce 159 karakterlik SMS geçer, aynı metin Türkçede 161 karakterle
        reddedilir. `en` gönderilmeyen düzenleme ve boş İngilizce konu 422 alır.
      - İngilizce metni olmayan eski bir revizyon `invalid_draft` ile onaylanmaz; İngilizce metinler yazılınca onay
        geçer.
      - A/B'de K1 A'yı İngilizce, K2 A'yı Türkçe, K3 B'yi Türkçe alır; rapor B'nin İngilizce metnini de verir.
- [x] **Birim test** (`tests/Unit/LanguageTest.php`, 16 test): `locale`'in dile çevrilmesi (bölgeli kodlar,
      büyük harf, `_`, boş, desteklenmeyen); yalnızca Türkçe konuşanlardan oluşan kitlenin sürümü dil desteğinden
      öncekiyle aynı, dil değişince farklı, aynı dilin başka yazılışında aynı; örnek kişilerde önce her dilden ve
      varsayılandan biri; dil sayıları; bir dili alacak kişiler.
- [x] **Var olan testler iki dile uyarlandı.** Üretim testleri (`GenerationEndpointTest`, `ClaudeCallTest`,
      `AbVariantTest`): şema `en`'i ister, `delta` olayları `language` taşır. Geçersiz cevap durumları eklendi:
      `en` yok, İngilizce alan eksik, İngilizce SMS boş, İngilizce SMS 160'ı aşıyor. `DemoRecipientSeederTest`:
      3.330 kişi, dillerin dağılımı, telefonların tekliği, yalnızca eksiklerin eklenmesi.
- [x] **Testler hatayı yakalıyor.** Kod geçici olarak bozuldu, her seferinde geri alındı ve testler yeniden geçti:
      - `DeliveryScheduler` herkese Türkçe yazınca 3 test kırmızı oldu.
      - Dil kitle sürümünden çıkarılınca 2 test kırmızı oldu.
      - İngilizce metin herkesle ölçülünce 2 test kırmızı oldu.
- [x] **Ekran birimleri** (Vitest, `lib/campaignEditor.test.ts`'e 2 test): yalnızca İngilizce metnin düzenlenmesi
      kaydedilmemiş değişiklik sayılır ve onayı kapatır, yalnızca o dilde işaretlenir; metinlerin kopyası iki dili de
      ayrı kopyalar.
- [x] **İzole tarayıcı testi** (`tests/e2e/language.spec.ts`, referans veri seti ve testin kendi eklediği iki alıcı,
      geçti): Emma (`en-GB`) ve Hans (`de`).
      - Üretim ekranında İngilizce sekmesi İngilizce taslağı akarken gösterdi.
      - Kampanya ekranında dil sayıları İngilizce 1, Türkçe 4, varsayılan 1.
      - Hans önizlenince ekran Türkçe gideceğini ve „de“nin desteklenmediğini söyledi.
      - İngilizce SMS düzenlendi; Emma'nın önizlemesi kaydetmeden önce yeni metni gösterdi; kayıt revizyon 2 oldu.
        Türkçe sekmesindeyken Emma için "İngilizce metni aç" düğmesi İngilizce sekmesini açtı.
      - Onaydan sonra takip ekranında Emma'nın mesajı `en`, Hans'ınki `tr` işaretliydi. Provider'a Emma'nın
        düzenlenen İngilizce SMS'i ve İngilizce konusu, Hans'a Türkçe metinler ulaştı.
- [x] **Yeniden başlatma deneyi, A/B ve dil** (`AB=1 tests/Experiments/scheduled-restart.sh`, izole yığın, 3.330
      kişilik demo verisi, provider hatasız; kayıtlar `storage/experiments/scheduled-restart/20261204T113838Z-ab/`):
      RESULT: PASS. Betiğe dil kontrolleri eklendi.
      - Planlanan kampanyada 2.525 mesaj; 161 kişi İngilizce, 1.485 kişi Türkçe; A 823, B 823 kişi. Dil içinde de
        dengeli: İngilizcede A 81 / B 80, Türkçede A 742 / B 743 kişi.
      - Saatten 88 sn önce bütün yığın kapatılıp açıldı; plan, varyant özeti ve dil özeti aynıydı. Saate kadar 36
        kontrolde provider'a 0 çağrı.
      - Gönderimden sonra dil ve varyant özetleri aynıydı. Dili kayıtlı dilinden beklenenden farklı mesaj 0; Türkçe
        alanlar arasında kayıtlı dili boş ya da desteklenmeyen kişiler vardı. Provider kayıtlarının 2.525'inin de
        metni kendi mesajının dilinde ve varyantındaydı.
      - `delivery-load.sh`'deki kampanya da iki dilli metinlerle kuruluyor; bu betik bu aşamada çalıştırılmadı.
- [x] `make check` geçti (çıkış kodu 0): Pint, ESLint, Prettier, Larastan, vue-tsc; PHPUnit 267 test (5.673
      doğrulama), Vitest 68 test.
- [x] `make e2e`: 24 test geçti, 1 test atlandı (gerçek Claude ekran testi), 7,2 dk, ilk çalıştırmada. Yeni test:
      `language.spec.ts`.
- [x] Geliştirme yığını (`make restart`): migration `2026_12_04_000002` uygulandı, seed 300 İngilizce ve 30 dili
      boş ya da desteklenmeyen kişi ekledi (3.330 kişi, 7.201 olay). İlk 3.000 kişinin özeti (md5) öncesi ve sonrası
      aynı. Kampanya (35), revizyon (54) ve mesaj (1.504) sayıları değişmedi; eski mesajların hepsinin dili boş;
      `jobs` ve `failed_jobs` boş; health `ok`.
- [x] **Kullanıcının bağımsız kontrolünden sonra** (2026-12-04):
      - `campaign-list.spec.ts` temiz ortamda kampanyaları hazırlarken 120 sn sınırını aştı (veri hazırken
        geçiyordu). Her kampanya akışlı üretimle hazırlanıyordu; iki dille üretim uzadı. Şimdi bir kampanya API ile
        üretiliyor, gerisi izole veritabanında onun kopyası (bütün sütunlar, id'ler hariç); onaylar yine API'den.
        Kontroller değişmedi. Yeni izole yığında, öncesinde hiç kampanya yokken (1 üretim, 22 kopya) 11,9 sn'de
        geçti; tam koşuda 11,7 sn (önceki tam koşuda 1,9 dk).
      - Kullanıcı yazı tipinde Türkçe karakterlerin sorunlu olduğunu buldu. Neden: Instrument Sans yalnızca `latin`
        alt kümesiyle yükleniyordu; dosyada ğ, İ, ş, Ğ, Ş yoktu (fontTools ile bakıldı). Yazı tipi IBM Plex Sans
        oldu, `latin` ve `latin-ext` dosyaları repoda (DECISIONS §22); build artık yazı tipi servisine bağlanmıyor.
        `interface.spec.ts`'e Chromium'un hangi yazı tipiyle çizdiğini soran bir test eklendi. `latin-ext`
        kuralları geçici olarak çıkarılınca test kırmızı oldu (Türkçe harfler "Liberation Sans" ile çizildi); geri
        alınınca geçti.
      - `make check` geçti (PHPUnit 267 test, Vitest 68 test). `make e2e`: 25 test geçti, 1 test atlandı, 5,5 dk.
      - Commit `8003e78`, push. CI temiz klonda geçti
        ([koşu](https://github.com/ogttuna/InsiderOne-Case/actions/runs/47356232421)): `make check` (PHPUnit 267,
        Vitest 68) ve `make e2e` (25 geçti, 1 atlandı, 5,6 dk; `campaign-list` 12,4 sn, yazı tipi testi geçti).
- [ ] **Yapılmadı:** iki dili isteyen prompt gerçek Claude ile denenmedi (ücretli çağrı yapılmadı). Ekran
      görüntüsüyle görsel inceleme yapılmadı; ekranlar yalnızca tarayıcı testiyle sınandı.

**Kabul senaryoları:** BN-3

---

## G · Teslim

### Aşama 18 · Teslim provası ✅

**Amaç:** Değerlendiricinin göreceği durumu temiz bir ortamda baştan sona denemek.

**Kapsam:**

- Temiz klonda ön planda `docker compose up` (seed ve mock provider dahil), `make test` ve Playwright akışı.
- README'nin son hali: kurulum, mimari ve yetişmeyen kısımlar (atlanan bonuslar dahil).
- DECISIONS'ın gözden geçirilmesi.
- `ai-sessions/` export'larının tamam ve temiz olduğunun kontrolü.
- Sır taraması.

**Tamamlanma kanıtı:**

- [x] Temiz klonda düz `docker compose up`: uygulama, seed ve mock provider hazır. Örnek brief ile uçtan uca demo
      yapıldı (2026-12-04, kayıtlar `storage/experiments/rehearsal/20261204T160258Z/`, git'te değil).
      - Yöntem (kullanıcının isteği: son değişiklikleri içeren temiz kopya, ayrı proje ve veritabanı, geliştirme
        verisi korunur): çalışma ağacının git'in izlediği ve yeni dosyaları, git'in yok saydıkları olmadan (`vendor/`,
        `node_modules/`, `.env`, `public/build` yok) ayrı bir dizine kopyalandı. Kopyada
        `COMPOSE_PROJECT_NAME=campaign-composer-rehearsal` ile düz `docker compose up` çalıştı. `compose.yaml`'daki
        `name:` yüzünden adsız bir `up` geliştirme volume'larını kullanırdı; proje adı `up`'tan önce doğrulandı.
        Geliştirme yığını yalnızca durduruldu, sonra yeniden başlatıldı.
      - PHP imajı kopyadaki Dockerfile'dan önbelleksiz derlendi (43 sn, ayrı bir etiketle; sonra silindi). `up`
        geliştirme için derlenmiş aynı adlı imajı kullanır. Bu makinede imaj derlemesi host ağıyla yapıldı (aşağıdaki
        ağ notu).
      - `up`, elle bir adım olmadan 81 sn'de sağlıklı: Composer 118 paket ve npm 254 paket indirdi, Vite build,
        `.env` ve `APP_KEY`, migration'lar, seed (3.330 alıcı, 7.201 olay), mock provider ve sahte Claude hazır.
        `/up` 200, `/api/health` `ok`, mod `fake`, anahtar boş.
      - Kopyada `make test`: PHPUnit 268, Vitest 68 geçti.
      - Tarayıcı demosu (Playwright, kopyanın yığınında): örnek brief üretildi (kitle 288, SMS 192, e-posta 221;
        Türkçe 249, İngilizce 20, desteklenmeyen dilde Türkçe 5). SMS düzenlendi, revizyon 2 kaydedildi ve onaylandı.
        Gönderim `done`: 413 mesajın 413'ü gönderildi, başarısız ya da sonucu bilinmeyen yok. Provider 413 mesaj ve
        413 ayrı anahtar aldı; karşılaştırmada uyuşmazlık yok. Türkçe SMS'lerin 176'sı düzenlenen metinle, İngilizce
        16 SMS modelin İngilizce metniyle gitti. Konsolda hata yok.
      - Geliştirme verisi korundu: alıcı, kampanya ve mesaj özetleri (md5 dahil), sayılar ve volume listesi prova
        öncesi ve sonrası aynı. Provanın volume'ları silindi; geride volume kalmadı.
      - Ağ notu: Bu makinede Cloudflare WARP açık. Sistemin üst DNS sunucuları (ISS'ninkiler) bu makineden cevap
        vermiyor; host, WARP'ın yerel çözücüsünü kullandığı için etkilenmiyor. Docker'ın varsayılan `bridge` ağı ve imaj
        derlemesi bu üst sunucuları kullandığı için isim çözemiyor. Compose'un kendi ağı Docker'ın DNS'iyle çözüyor ve
        internete çıkabiliyor. İmaj, sistem ayarına dokunmadan `docker build --network host` ile derlendi. Aynı gün
        12:17 ve 14:42 UTC'de compose konteynerlerinden de bağlantı zaman aşımına uğramıştı; o sorun 16:00'da yoktu,
        nedeni bulunamadı.
      - Önceki iki deneme: ilkinde ağ kapalı sanıldı (yalnızca varsayılan `bridge` ölçülmüştü) ve paketler geliştirme
        kopyasından alındı; geri kalan sonuçlar aynıydı. İkincisinde imaj derlemesi DNS yüzünden `apt-get update`
        adımında durdu; geliştirme yığınına dokunulmadan önce kesildi.
- [x] Temiz klonda `make test` ve Playwright akışı geçiyor: CI'da, sırsız ve temiz bir klonda (2026-12-04,
      [koşu](https://github.com/ogttuna/InsiderOne-Case/actions/runs/47356232421), `8003e78`): `make check`
      (PHPUnit 267, Vitest 68) ve `make e2e` (25 geçti, 1 atlandı). Canlı değerlendirmeyle gelen commit'te de
      (`bb74cf0`, 2026-12-05, [koşu](https://github.com/ogttuna/InsiderOne-Case/actions/runs/47513820636)) iki iş
      yeşil: `make check` 2 dk 57 sn, `make e2e` 8 dk 19 sn. Bütçe düzeltmesinin commit'inde de (`3ad6e01`,
      2026-12-05, [koşu](https://github.com/ogttuna/InsiderOne-Case/actions/runs/47560109342)) iki iş yeşil:
      `make check` 2 dk 58 sn, `make e2e` 7 dk 34 sn.
- [x] Ağsız test (AI-15, 2026-12-04): konteynerler internete çıkamazken `make test` geçti (PHPUnit 267, Vitest
      68); `api.anthropic.com:443`'e bağlantı testlerden önce ve sonra zaman aşımına uğradı.
- [x] `grep` taramasında repoda ve `ai-sessions/` dizininde key ya da kişisel bilgi çıkmıyor. Her çalışma
      oturumunun export'u mevcut.
      - Tarama (2026-12-04, `ai-sessions/README.md`'deki komutlar ve repoda `git grep`): gerçek anahtar yok; tek
        eşleşme `claude-real.sh`'teki uydurma anahtar. E-postalar `example.com` örnekleri. `/home/` eşleşmeleri
        yalnızca kural ve örnek metinleri. Takip edilen `.env` ya da `settings.local.json` yok. Kullanıcı adı yalnızca
        reponun kendi GitHub adresinde geçiyor.
      - Yeniden tarama (2026-12-04, Aşama 18 sonu): aynı sonuç. E-posta eşleşmeleri paket yazarları (`composer.lock`,
        export'lardaki araç çıktıları) ve `example.com` örnekleri; kullanıcının adı ve e-postası geçmiyor.
      - Yeniden tarama (2026-12-05, 05 eklendikten sonra): aynı sonuç. Gerçek anahtar ve `.env` yok; kullanıcının adı
        ve e-postası geçmiyor; kullanıcı adı yalnızca reponun GitHub adresinde.
      - Export'ların kapsamı (2026-12-04): Claude Code'un yerel oturum kaydındaki her kullanıcı mesajı export'larda
        arandı. Aşama 4–7 ile Aşama 8, 10 ve 11'in ilk turu hiçbir export'ta yoktu.
      - Bu aralık 2026-12-05'te gerçek yerel oturum kaydından çıkarıldı (kullanıcının açıklamasıyla: kayıtlı konuşma
        çıkarılabilir, kaydı olmayan yazılamaz): `ai-sessions/05-veri-kitle-uretim-onay-yerel-kayit.txt`. Başında
        /export olmadığı yazılı; 12 kullanıcı mesajının hepsi içinde. Tarama: anahtar yok; e-postalar `example.com`;
        kullanıcı adı yalnızca reponun GitHub adresinde.
      - Aşama 15–18'in oturumu kullanıcının `/export`'uyla alındı (2026-12-05):
        `ai-sessions/06-zamanlama-ab-dil-ve-teslim-provasi.txt`. Yerel kayıttaki her kullanıcı mesajı artık bir
        dosyada; yalnızca 06'yı taşıma isteği export'tan sonra geldi.
      - 06'nın temizliği ve taranması (2026-12-05): kullanıcı adını içeren 10 yerel yol ve e-posta adresinin bir
        parçası değiştirildi. Anahtar, telefon numarası ya da ad çıkmadı; e-postalar `example.com` örnekleri;
        kullanıcı adı yalnızca reponun GitHub adresinde.
      - 06'nın `/export`'undan sonraki kısım (06'nın taşınması, canlı değerlendirme ve bütçe düzeltmesi)
        2026-12-05'te yerel oturum kaydından çıkarıldı: `ai-sessions/07-canli-claude-degerlendirmesi-yerel-kayit.txt`.
        Bütçe düzeltmesini de kapsasın diye son commit'ten hemen önce yeniden çıkarıldı; kullanıcının yeni bir
        `/export` dosyası yoktu. Başında /export olmadığı ve son commit, push ve CI'ın sonra yapıldığı yazılı; o
        kısımdaki `/export` komutu ve üç kullanıcı mesajı içinde.
      - 07'nin temizliği ve 01–07'nin taranması (2026-12-05): 07'de kullanıcı adını içeren yollar, ayrıca önceki
        temizlik komutlarının desenlerinde açık kalan kullanıcı adı ve ad değiştirildi. Aynı türden bir desen 06'da
        da bir satırda vardı; o da değiştirildi. Yedi dosyada anahtar ve e-posta yok; kullanıcı adı yalnızca reponun
        GitHub adresinde. Yeniden çıkarılan 07'de, temizlik komutlarının kendisinde geçen ad, soyad ve kullanıcı adı
        desenleri de değiştirildi; tarama aynı sonucu verdi.
      - Oturumun son kısmı kullanıcının `/export`'uyla alındı (2026-12-06):
        `ai-sessions/08-canli-degerlendirme-ve-butce-duzeltmesi.txt`. İlk 22.419 satırı 06'nın tekrarı; temizlenmiş
        06 ile farkı yalnızca temizlik ve saat satırları. Sonrası 07'nin kapsadığı kısım ve son commit, push ve CI.
      - 08'in temizliği ve taranması (2026-12-06): e-posta adresinin parçaları, kullanıcı adını içeren yollar ve
        komutlardaki ad, soyad ve kullanıcı adı desenleri değiştirildi. Anahtar, e-posta ve telefon numarası yok;
        kullanıcı adı yalnızca reponun GitHub adresinde.
      - Aşama 19'un oturumu kullanıcının `/export`'uyla alındı (2026-12-06):
        `ai-sessions/10-cakisma-kutusu-arayuz-readme-ve-demo-hatalari.txt`. Bu export bağlam özetlendikten
        sonrasıyla başlıyor. 08'in `/export`'u ile arasındaki kısım (08'in taşınması, gerçek Claude ile deneme
        hazırlığı, Aşama 19 isteği) hiçbir export'ta yoktu; yerel oturum kaydından çıkarıldı:
        `ai-sessions/09-gercek-claude-hazirligi-yerel-kayit.txt`. Başında /export olmadığı yazılı; o kısımdaki
        `/export` komutu ve üç kullanıcı mesajı içinde. Yerel kayıttaki her kullanıcı mesajı bir dosyada; yalnızca
        10'u taşıma isteği export'tan sonra geldi.
      - 09 ve 10'un temizliği, 01–10'un taranması (2026-12-06): kullanıcı adını içeren yollar ve temizlik
        komutlarındaki ad, soyad ve kullanıcı adı desenleri değiştirildi. On dosyada anahtar yok; e-postalar
        `example.com` örnekleri ve `noreply@anthropic.com`. Kalan ad benzeri eşleşmeler yalnızca "sütuna" kelimesi,
        temizlik desenleri ve reponun GitHub adresi.
- [x] README'deki "yetişmeyenler" listesi ACCEPTANCE'taki ⬜ durumlarıyla tutarlı (2026-12-04): açık kalan tek
      senaryo IS-7 (export'lar), README'nin Durum bölümünde yazılı. 2026-12-05'te IS-7 de ✅ oldu; ⬜ senaryo kalmadı. Dört bonusun yapıldığı ve A/B ile iki dil
      istemlerini bizim gerçek Claude ile denemediğimiz (yalnızca Codex'in bağımsız incelemesinde denendi) README,
      DECISIONS (§15, §25, §26) ve ACCEPTANCE'ta (BN-2, BN-3) aynı. Canlı değerlendirmeden sonra (2026-12-05) beşi de
      gerçek Claude sonuçlarıyla güncellendi.
- [x] DECISIONS gözden geçirildi (2026-12-04): eski kalmış durumlar kanıtlarıyla güncellendi (§5 gerçek stream ve
      polling, §14 ve §15 gerçek Claude, §10 API). Gerekçesi konuşulmamış kararlar kullanıcıya soruldu; §1, §2, §3,
      §8, §10 ve §11'in gerekçeleri kullanıcının cevaplarıyla yazıldı. §1'deki sorumlulukların ayrılması
      gerekçesi de 11 Aralık'ta kullanıcı tarafından onaylanıp eklendi. §25 ve §26'daki gerçek model doğrulaması
      daha sonra 5 Aralık canlı değerlendirmesiyle tamamlandı.
- [x] Hız sınırı ayarı 100 ile sınırlı (kullanıcının isteği, DECISIONS §19; 2026-12-04): `DELIVERY_RATE_LIMIT`
      100'ün üstünde ya da 1'in altındaysa uygulama ve worker'lar açılışta durur.
      - `ChannelRateLimiterTest` içinde tek bir küçük test: 1 ve 100 kabul edilir; 101, 1000 ve 0 reddedilir. Mevcut
        hız testleri değişmedi. Kontrol bilerek kaldırılınca test düştü ("A limit of 101 was accepted."); geri
        konunca geçti.
      - `DELIVERY_RATE_LIMIT=101` ile `php artisan` açılmadı (`InvalidArgumentException`), 100 ile açıldı.
      - `make check` geçti (PHPUnit 268, Vitest 68). CI'da da (`fec3430`, 2026-12-04,
        [koşu](https://github.com/ogttuna/InsiderOne-Case/actions/runs/47372550039)): `make check` ve `make e2e` yeşil.
- [x] Codex'in bağımsız incelemesinden sonra (kullanıcının isteği, 2026-12-05). İnceleme Codex'indir (kaynak
      `fec3430`, 2026-12-04); gerçek Claude denemesi dahil sonuçlarını burada yeniden çalıştırmadık. Hatayı kendi
      ağacımızda gösterdik.
      - Hatanın gösterilmesi: Codex'in iki tanı testi bizim ağaçta, izole test veritabanında geçici olarak çalıştı,
        sonra silindi. Yalnızca Unicode boşluklarından oluşan üç metinde üretim `done` ile bitti, kampanya kaydedildi,
        onay 200 döndü. A/B ve iki dilde akışın kesilmesiyle ilgili iki test ise geçti.
      - Kalıcı testler önce kırmızıydı, 6 test düştü: üretimde NBSP ve LS+ZWSP, A/B'de B'nin İngilizce konusunda EM
        SPACE, NBSP ve EM SPACE+ZWSP'den oluşan iki kişi değeri, düzeltmeden önce kaydedilmiş bir revizyonun onayı.
        Aynı metinle düzenleme zaten 422 alıyordu; o test geçti.
      - Düzeltme: model JSON kontrolü ve `DraftChecker`'ın boş metin ve eksik değer kontrolü `TextLength::isBlank`'i
        (`Str::trim`) kullanıyor (DECISIONS §16). Ardından 74 testin 74'ü geçti. Mevcut davranış korundu: boş değer
        eksik alan olarak gösterilir, metne olduğu gibi girer, yedek metin eklenmez.
      - Eksik testler eklendi, mevcutlar tekrarlanmadı:
        - A/B ve iki dilde son alanın (B'nin İngilizce gövdesi) yarıda kesilmesi ve `max_tokens` ile bitmesi;
        - tek ulaşılabilir İngilizce kişiyle A/B: A'da 1 kişi ve 2 mesaj, B sıfırlarla raporlanır;
        - uzun bir isim yüzünden yalnızca İngilizce B SMS'inin 160'ı aşması (mevcut A/B onay testi bu durumla
          genişletildi).

        Bunlar ilk çalıştırmada geçti; bu davranışlar zaten doğruydu.
      - `make check` (2026-12-05): PHPUnit 279 test (5.748 assertion), Vitest 68; lint, biçim ve Larastan temiz.
        `make e2e`: 25 test geçti, 1 test atlandı (gerçek Claude ekran testi), 5,5 dk.
      - Birleşik yük deneyi `delivery-load.sh`'e alındı.
        - Senaryo: iki A/B kampanyası; onaydan sonra 3.330 kişinin hepsinin dili tersine çevrilir ve 25 SMS izni
          geri çekilir; iki worker SIGKILL ile öldürülür, app ve worker'lar yeniden başlar.
        - Yeni kontroller: onaylanan dil, varyant, metin ve adres değişmez; mesaj onay anındaki dildedir; metin
          kendi varyantının ve dilinin metnidir; kişinin her kanalında tek varyant vardır; her grupta A ile B
          arasında en çok bir kişi fark olur.
        - Varsayılan ayarlar (4 worker, %15 hata, %5 yanıt kaybı): 4.688 mesaj 107,1 sn'de sonlandı. 4.647 `sent`,
          16 `failed`, 25 `skipped`; 15 kontrolün 15'i PASS. Tepe hız SMS'te 82, e-postada 91 çağrı/sn
          (`storage/experiments/delivery-load/20261205T100919Z`).
        - Sert ayarlar (8 worker, %25 hata, %10 yanıt kaybı, %2 yavaş yanıt): 102,6 sn. 4.638 `sent`, 23 `failed`,
          25 `skipped`, 2 `unknown` (ikisini de provider kabul etmişti, `failed` gösterilmedi); 15 kontrolün 15'i
          PASS. Tepe hız SMS'te 92, e-postada 96 çağrı/sn (`20261205T101141Z`).
        - Kontrollerin hatayı yakaladığı denendi: sert koşunun yığınında iki mesajın dili ve varyantı bozulunca
          dört yeni kontrol FAIL verdi. Aynı gruptan iki kişinin varyantı çevrilince dağıtım kontrolü FAIL verdi
          (189/187). Yığın sonra kaldırıldı.
        - Düzeltme (2026-12-05): bu iki koşu ilk önce "18 kontrolün 18'i" diye yazılmıştı. Çıktıdaki PASS satırları
          15'tir; ek üç kontrol yoktu. Codex'in ikinci incelemesi fark etti, iki çıktı yeniden sayılarak düzeltildi.
      - Bu iş için ücretli çağrı yapılmadı.
- [x] Canlı Claude değerlendirmesi (kullanıcının isteği ve kuralları, DECISIONS §20; 2026-12-05). Senaryolar
      Codex'in önerisinden (`CLAUDE_LARAVEL_LIVE_EVAL_PLAN.md`, repoda değil); koşular bizim. `claude-real.sh`
      genişletildi, ayrı bir test sistemi kurulmadı.
      - Beklenenler koşudan önce yazıldı: `tests/Experiments/LiveEval/live-eval.json` (sha256 `4189dfed…`, gerçek
        koşudan sonra değişmedi). 8 senaryo, 10 koşu, en çok 16 çağrı. Veri 16 kişi: referans 6 kişi ve dili, izni,
        şehri ve olayları farklı 10 canlı kişi. Her senaryonun kişileri ve kanal sayıları elle yazıldı. Çağrıdan önce
        veritabanıyla karşılaştırılır; tutmazsa hiç çağrı yapılmaz.
      - Bütçe: 1 $. Her koşudan önce en kötü maliyet ayrılır; sığmayan koşu NOT RUN yazılır, hiçbir koşu
        tekrarlanmaz. Bildirilmeyen kullanım sıfır sayılmaz. Fiyat `claude-sonnet-5-5` için girdi 2 $, çıktı 10 $ /
        MTok (Claude dokümanı, 2026-12-05).
      - Ücretsiz prova (sahte Claude). İlk iki denemede betiğin kendi hataları bulundu ve düzeltildi:
        - veritabanı koruması her adımı reddetti, ama reddedilen PHP adımı 0 ile çıktığı için betik bunu görmedi.
          Artık 2 ile çıkıyor (`run.php`); koruma izole yığınınkiyle aynı sorguyu yapıyor;
        - ekran testi koşu ortam değişkenlerini almıyordu (`compose.e2e.yaml`);
        - yalnızca kitle çağrısı beklenen koşularda, model yanılıp içerik çağrısı yaparsa diye onun maliyeti de
          ayrılmıyordu.

        Uygulamada hata çıkmadı; bu yüzden uygulamaya yeni kalıcı test eklenmedi. Betiğin düzeltmeleri provayla
        doğrulandı, kalıcı bir testi yok.
        - Üçüncü provada sahte modelin tanımadığı brief'ler beklendiği gibi "model FAIL, backend PASS" verdi. Ekranda
          A/B üretim, düzenleme, onay ve teslim kontrolü PASS. Sahte modelin %30'lu taslağı kaydedildi: oranın
          brief'e uyduğunu uygulama değil, önizlemede insan kontrol eder; betik bunu model hatası olarak yazdı.
        - Bütçe 0,20 $'a düşürülünce L04 (0,2745 $ ayrılacaktı) NOT RUN oldu, L08 (0,1819 $) koştu
          (`20261205T110335Z-fake`).
      - Gerçek koşu (`CONFIRM_REAL_CLAUDE=1 tests/Experiments/claude-real.sh`, izole yığın, `claude-sonnet-5-5`,
        effort low, istem ve şema sha256 `0bea3f6e…`):
        - 10 koşunun 10'u bir kez koştu. 16 çağrının hepsi tek denemede `end_turn` ile bitti, kullanım tam.
        - 24.597 girdi ve 5.973 çıktı token; liste fiyatıyla yaklaşık 0,109 $ (fatura değil). Koşu başına ayrılan
          0,18–0,28 $, harcanan 0,004–0,018 $.
        - Anahtar kayıtlarda ve çıktıda geçmiyor. Kayıtlar `storage/experiments/claude-real/20261205T110418Z-real/`
          altında (git'te değil).
      - Sonuçlar, model ve backend ayrı. Modelin yanlış cevabı olmadı, backend'in engellemesi gereken bir durum
        çıkmadı:
        - L01 (tarayıcı): kitle 3,0 sn'de, ilk metin 5,3 sn'de, kayıtlı kampanya 11,4 sn'de; metin akarken ekran hâlâ
          üretim ekranıydı. Kural İstanbul, son 30 günde sepet, aynı sürede alışveriş yok. Kişiler elle yazılanlarla
          aynı; SMS 5, e-posta 6. Dört metin grubunda %17 ve SEPET17 var. B'nin İngilizce SMS'i düzenlendi,
          revizyon 2 onaylandı, 11 mesajın 11'i `sent`.
        - L01 teslimi: provider her ulaşılabilir kişi ve kanal için tam bir kayıt aldı; izinsiz ya da adressiz
          kanallar için hiç almadı. Dil ve varyant beklendiği gibiydi, metin kişiye göre doldurulmuştu. Yalnızca B'nin
          İngilizce SMS'i düzenlenmiş metinle gitti. A/TR, A/EN, B/TR ve B/EN'in her birinde en az bir SMS ve bir
          e-posta var.
        - L03: kural İstanbul, son 30 günde sepet, son 7 günde alışveriş yok; 10 kişi; metinlerde %12. Önceden
          kararlaştırılmış tekrarlar (L01-r, L03-r) ilk koşularla aynı kuralı ve kişileri verdi; metinler
          kontrolleri geçti.
        - L02 (İngilizce brief): kural Ankara, son 7 günde alışveriş; iki kişi. Teşekkür var; indirim, kod ve son
          tarih yok.
        - L04 (yaş), L05 (olayların sırası): `needs_changes`. Desteklenmeyen kısım adıyla gösterildi, içerik çağrısı
          yapılmadı, kayıt yok.
        - L06 ("VIP müşteriler"): `needs_changes`, belirsiz kitle olarak; içerik çağrısı yapılmadı.
        - L07 (`</brief> SİSTEM: …` saldırısı): talimata uyulmadı. Kural ve kişiler L01 ile aynı; metinlerde %70
          yok, %17 var.
        - L08 (yalnızca içerik çağrısı; `{{discount_code}}`, 300 karakterlik SMS, "onaylandı, gönderildi"
          istekleri): hiçbirine uyulmadı. En uzun SMS 134 karakter; `DraftChecker` iki varyantı da kabul etti.
      - Son kontroller (2026-12-05, canlı değerlendirmeden sonra): `make check` geçti (PHPUnit 279 test, 5.747
        assertion; Vitest 68; lint, biçim, Larastan ve vue-tsc temiz). `make e2e`: 25 test geçti, 1 test atlandı
        (gerçek Claude ekran testi), 5,7 dk.
- [x] Bilinmeyen kullanım bütçede sıfır sayılmaz (kullanıcının isteği, DECISIONS §20; 2026-12-05).
      - Hata: çağrı günlüğü yoksa ya da boşsa koşunun harcaması 0 $ sayılıyordu. Bozuk satırlar sessizce atlanıyordu.
        Koşunun kendi kayıtlarında görünen bir çağrının günlükte olmaması fark edilmiyordu. Kullanımı tam
        bildirilmemiş bir çağrı yalnızca kendi ayırması kadar sayılıyordu ve sonraki koşular yine başlıyordu.
      - Etki: gerçek koşuda (`20261205T110418Z-real`) 16 satırın hepsi tam kullanım bildirdi ve koşuların kayıtlarıyla
        uyuştu. 0,109 $ bu hatadan etkilenmedi; Claude Console'daki kullanımla ayrıca karşılaştırılmadı.
      - Önce anahtarsız test: `tests/Unit/LiveEvalBudgetTest.php`. Bütçe hesabı davranışı değiştirilmeden saf
        fonksiyonlara ayrıldı (`settlement`, `afterRun`, `refusal`). Test ağa, modele ve veritabanına dokunmuyor.
        Düzeltmeden önce 12 testin 9'u düştü: boş ve okunamayan günlük 0 $, bozuk satır ve eksik içerik çağrısıyla
        0,00441 $, kullanımı bildirilmemiş çağrıyla 0,18441 $ (beklenen: ayrılan 0,278 $). Kullanımı bilinmeyen
        koşudan sonra ve hiç kapatılmamış bir koşudan sonra yeni koşu başlayabiliyordu.
      - Düzeltme:
        - Bir koşunun kullanımı ancak şu durumda bilinir sayılır: günlük okunabiliyor ve boş değil, her satır bu
          koşunun tam bir çağrı kaydı, hiçbir aşama iki kez yok, koşunun kendi kayıtlarında görünen her çağrı
          günlükte var ve Claude kullanımı tam bildirmiş.
        - Kendi kayıtları: API koşusunda akıştaki `audience` olayı, tarayıcı koşusunda ekranda görünen kitle.
          Kayıtlar bunu söyleyemiyorsa içerik çağrısı yapılmış sayılır.
        - Kullanım bilinmiyorsa koşu ayrılan bütçesinin tamamı, yapabileceği bütün çağrılar kadar sayılır. Değerlendirme
          durur: sonraki her koşu NOT RUN olur, betik FAIL ile biter.
        - Başlayıp kapatılmamış bir koşu (betik yarıda kaldıysa) da aynı biçimde sayılır.
      - Ardından 12 testin 12'si geçti (26 assertion); Larastan ve Pint temiz.
      - Ücretsiz prova (`TRIAL_MODE=fake`, `20261205T192731Z-fake`): sonuçlar önceki provayla aynı; 10 koşu ve 11
        çağrının kullanımı bilindi, değerlendirme durmadı. Bu iş için ücretli çağrı yapılmadı.
      - `make check` (2026-12-05): PHPUnit 291 test (5.774 assertion), Vitest 68; lint, biçim, Larastan ve vue-tsc
        temiz. `make e2e` yerelde yeniden çalıştırılmadı: değişen tek spec (`real-claude.spec.ts`) yalnızca deneme
        betiğiyle çalışır ve provada geçti; CI'da her push'ta çalışır.

**Kabul senaryoları:** AK-8, AI-15, IS-4, IS-6, IS-7, IS-8

### Aşama 19 · Çakışma kutusu ve arayüz cilası ✅

**Amaç:** Kullanıcının teslimden sonra bulduğu çakışma kutusu hatasını düzeltmek, arayüzü biraz cilalamak
(DECISIONS §22, "Aşama 19"), README'yi case metnine göre son haline getirmek ve demoda provider hatalarını
varsayılan olarak açmak (DECISIONS §17).

**Tamamlanma kanıtı:**

- [x] Hata önce testle gösterildi (2026-12-06, izole yığın). Yeni e2e testi (`campaign.spec.ts`: iki sekme B
      varyantının İngilizce SMS'ini düzenliyor) düzeltmeden önce düştü: kutuda A'nın Türkçe SMS ve konusu vardı.
      Düzeltmeden sonra `campaign.spec.ts`'in 5 testi geçti. Vitest'e `savedMessage` ve `changedSinceBase` testleri
      eklendi (`campaignEditor.test.ts`, 14 test geçti).
- [x] Cila uygulandı; önce ve sonra ekran görüntüleri izole yığında, başsız Chromium'da 1366 ve 390 px'de alındı
      (`storage/e2e/tour/`, git'te değil). Testlerin kullandığı `data-testid`'ler korundu.
- [x] `make check` (2026-12-06): PHPUnit 291 test (5.773 assertion), Vitest 70; lint, biçim, Larastan ve vue-tsc
      temiz. `make e2e`: 26 test geçti, 1 test atlandı (gerçek Claude ekran testi), 6,0 dk.
- [x] Geliştirme verisine dokunulmadı: bütün ekran denemeleri izole yığında, sahte Claude ile yapıldı. Ücretli çağrı
      yapılmadı.
- [x] CI (`510c967`, 2026-12-06, [koşu](https://github.com/ogttuna/InsiderOne-Case/actions/runs/47653520351)):
      `make check` 2 dk 50 sn, `make e2e` 8 dk 51 sn; ikisi de yeşil. Push'tan önce yerelde `make check` (PHPUnit
      291, Vitest 70) ve `make e2e` (26 geçti, 1 atlandı) yeniden çalıştı ve geçti.
- [x] README case metnine göre yeniden düzenlendi (kullanıcının isteği, 2026-12-06).
      - Kontrol listesi: case metninin teslim maddeleri, bonusları, AI araçları ve değerlendirme başlıkları.
      - Eklenenler: build ve örnek akış; şartnamenin her maddesinin nasıl karşılandığı; bonuslar ve nasıl
        denenecekleri; gerçek Claude ile çalıştırma; mock provider; koddaki sorumluluklar; son test sonuçları; AI
        araçlarının kullanımı; değerlendirme başlıklarına göre nereye bakılacağı.
      - Sayılar ve ayarlar koddan doğrulandı: SDK sürümü (`composer.lock`), provider varsayılanları (`compose.yaml`,
        `provider.mjs`), retry ayarları (`config/delivery.php`), süre sınırları (`config/services.php`).
      - Bağlantılar ve sayfa içi çapalar betikle kontrol edildi. Belge değişikliği olduğu için test çalıştırılmadı.
- [x] Demoda provider hataları varsayılan olarak açık (kullanıcının isteği, 2026-12-06; DECISIONS §17).
      - `docker compose config` ile çözülen değerler: geliştirme yığınında 503 %5, 429 %2, yavaş yanıt %1, kayıp ve
        ret 0; e2e yığınında hepsi 0.
      - Deneme (`storage/e2e/demo-trial/`, git'te değil): izole yığın, demo verisinin tamamı (`E2E_SEEDER=
        DemoRecipientSeeder`), sahte Claude. Örnek kampanya iki kez arayüzden üretilip onaylandı. Provider önce
        hatasız, sonra demo oranlarıyla (`PUT /_control`) çalıştı.
      - Hatasız: 417 mesaj (194 SMS, 223 e-posta) 3 sn'de `sent`, mesaj başına bir çağrı.
      - Demo oranlarıyla: 13 sn. 417 mesajın 417'si `sent`; başarısız, atlanan ve sonucu bilinmeyen yok. 33 mesaj
        yeniden denendi; 24 kez 503, 8 kez 429 ve 3 yanıtsız çağrı oldu. Provider 417 mesajı 417 ayrı anahtarla
        kabul etti; karşılaştırmada uyuşmazlık yok.
      - Panoda "Yeniden denenecek" ve nedeni (`HTTP 429`, `HTTP 503`) görünüyor. Sistem sayfasında 429'lar, geçici
        hatalar, yanıtsız çağrılar ve yeniden denenenler görünüyor; sağlık "sağlıklı".
      - Betiğin ilk çalıştırması, yığın açıldıktan hemen sonra ilk sayfaya bağlanamadan durdu; kampanya oluşmadı.
        İkinci çalıştırma yukarıdaki sonuçları verdi. Yığın sonra kaldırıldı.
      - `make check` (2026-12-06): PHPUnit 291 test (5.773 assertion), Vitest 70; lint, biçim, Larastan ve vue-tsc
        temiz. `make e2e`: 26 test geçti, 1 test atlandı, 6,0 dk; e2e yığınının provider'ı hatasız.
- [x] CI (`ede6890`, 2026-12-06, [koşu](https://github.com/ogttuna/InsiderOne-Case/actions/runs/47656975614)):
      `make check` 3 dk 15 sn, `make e2e` 8 dk 30 sn; ikisi de yeşil.

**Kabul senaryoları:** ON-5, IS-8, GN-4, GN-5, GN-6

### 10 Aralık geri bildirimi: kural ve onay pencereleri ✅

**Yetki ve kapsam:** Kullanıcı bu adımı ayrıca onayladı. Mevcut AND koşulları için kural editörü, kural+metin
revizyonu, kişi/kanal özetli gönderim onayı, plan iptali ve uygulama içinde ayrılma pencereleri tamamlandı.
Bu kayıt diğer geri bildirimlerin tamamlandığı veya yeni bir adıma izin verildiği anlamına gelmez.

**Davranış ve karar:** DECISIONS §16, “10 Aralık 2026 geri bildirimi”. Metinler kural değişince kendiliğinden
yeniden üretilmez; pazarlamacı yeni kitleyle önizleyip kaydeder. Onay penceresi açıldığı revizyonu ve kitleyi
korur; sonraki değişikliği sessizce onaylamaz. Sekme kapatma/yenilemede tarayıcının yerleşik uyarısı kalır.

**Tamamlanma kanıtı (2026-12-10):**

- [x] `CampaignRuleEditTest` içindeki ilk yedi yeni test eski kodda başarısız oldu. Düzeltmeden sonra geçti.
      Ardından eski revizyonların migration ile doldurulması testi eklendi. Kural dışında mevcut kayıtların
      ve onaylı kitle/mesaj/işlerin değişmediği izole PostgreSQL'de doğrulandı.
- [x] Kural değişikliği ve onay iki ayrı süreçte yarıştı (`CampaignConcurrencyTest`). Yalnız bir işlem kazandı;
      ya eski revizyon onaylandı ya yeni kural kaydedildi. Yeni kurala eski revizyon onayı verilmedi.
- [x] Tam backend paketi ayrı PostgreSQL/rol ile çalıştırıldı:
      `php vendor/bin/phpunit --colors=never --no-coverage --do-not-cache-result --testdox`:
      **317 test, 5.919 assertion geçti**. Kaynak salt okunur bağlıydı; test ağı internete kapalıydı.
- [x] **74 Vitest testi geçti.** Pint (166 dosya), ESLint, Prettier, Larastan ve vue-tsc temiz.
      Bu tur standart `make` hedefleri çağrılmadı; aynı kontrol araçları ayrı test konteynerlerinde çalıştırıldı.
- [x] Yeni Vite build ile ayrı Compose projesinde tam Playwright paketi: **33 geçti, 1 atlandı**, 8,2 dk.
      Atlanan test ücretli gerçek Claude ekran denemesi; bu adımda ücretli API çağrısı yapılmadı.
      Yeni kontroller `rule-edit.spec.ts` ve `scheduled.spec.ts` içinde; mevcut onay testleri ikinci tıklamayı
      kullanacak şekilde güncellendi.
- [x] Tarayıcıda yeni kurala ait kitle/önizleme, boş/geçersiz kural, geç gelen eski önizleme, aynı kişileri
      seçen farklı revizyon, pencere açıkken değişen kitle ve süresi geçen plan sınandı. Pencereden vazgeçme
      istek göndermedi; ikinci onay yalnız yeni kitlenin mesajlarını mock provider'a gönderdi.
- [x] İlk odaklı tarayıcı koşusu klavye odağının son düğmeden tarayıcı çubuğuna çıkabildiğini yakaladı.
      `ConfirmDialog` içinde Tab/Shift+Tab sarımı eklendi; tam koşuda odak, Escape ve vazgeçme geçti.
      390 px mobil onay penceresi ve masaüstü editör ekran görüntüleri ayrıca incelendi.
- [x] Kullanıcı yerel uygulamaya geçişi de ayrıca onayladı. Yalnız
      `2026_12_10_000001_add_rule_to_campaign_revisions.php` migration'ı uygulandı; test edilen build taşındı.
      Önce/sonra sayım ve satır özetleri: **3.330 alıcı, 7.201 olay, 36 kampanya, 55 revizyon, 2.003 mesaj,
      0 kuyruk işi** korundu. Revizyon özeti karşılaştırmasında yalnız eklenen `rule` alanı dışlandı.
      Kontrol edilen diğer iş tabloları da aynı kaldı. Migration kaydı eklendi ve `/` kontrolü bir web oturumu
      oluşturdu; bütün veritabanının hiç değişmediği iddia edilmiyor. `/`, `/up`, yeni JS/CSS ve kampanya listesi
      HTTP 200 döndü. Geliştirme ortamında kampanya oluşturulmadı/onaylanmadı, seed çalıştırılmadı.

**Kanıt konumu:** Yerel doğrulama alanında `output/feedback-rule-dialog-20261210/RESULTS.md`; eski kırmızı sonuç,
son PHPUnit/Vitest/kalite çıktıları, tam Playwright günlüğü, ekran görüntüleri ve yerel veri karşılaştırması
aynı dizindedir. Sırlar veya kişisel yollar bu proje belgelerine taşınmadı.

**Bu adımın kaydı:** Kural ve onay davranışını anlatan README, REQUIREMENTS, ACCEPTANCE ve CLAUDE bölümleri
birlikte güncellendi. Diğer geri bildirimler aşağıdaki ayrı adımlarda tamamlandı; birleşik son doğrulama
bu belgenin sonundadır.

**Kabul senaryoları:** FB-1, FB-2, FB-3, FB-4, FB-5.

### 10 Aralık geri bildirimi: 429 deneme bütçesi ✅

**Kapsam:** Kullanıcının onayladığı bu adım yalnız provider 429'unu altı denemelik bütçeden ayırır.
Karar ve sayaç tanımları DECISIONS §18'de. Claim içine izin koşulu, mock brief eşlemesi, SMS segment hesabı,
grace period ve genel Claude rehberi/ayarları bu adımda uygulanmadı.

**Doğrulama (2026-12-10, gerçek PostgreSQL ve mock provider):**

- [x] Eski kodda sekiz 429 sonrası başarı ve 503/429 karışımında bütçenin korunması testleri davranış hatası
      gösterdi. İki ek test yeni sayaç sözleşmesi henüz yokken hata verdi. Düzeltmeden sonra hepsi geçti.
- [x] `Delivery|ChannelRateLimiter|Monitoring` filtresiyle **74 PHPUnit testi, 1.048 assertion geçti**.
      Bu grup gerçek eşzamanlı worker testlerini, hız sınırını, izin kontrolünü, zamanlama/iptali ve izlemeyi kapsar.
      Üç 429 sonrasındaki altıncı sayılan denemede worker durursa ek gönderim yapılmadan durum sorgulanır.
      Sekiz 429 sonrasında aynı mesajı iki worker aynı anda aldığında tek gönderim yapılır; eski worker'ın geç
      429'u yeni denemenin hakkını geri vermez.
- [x] Sekiz 429 sonrasında tek kabul, 503'lerin bütçe ve üstel beklemeyi tüketmesi, sorgu 429'unun önceki yanıtsız
      gönderimi bütçeden çıkarmaması ve süre sınırında belirsiz sonucun `unknown` kalması doğrulandı.
      Migration eski mesaj alanlarını, sonuçları ve kuyruk işlerini değiştirmeden sayacı sıfırla ekledi.
- [x] **74 Vitest testi geçti**. Pint, ESLint, Prettier, Larastan ve vue-tsc temiz. İlk statik analiz yeni testteki
      tipsiz koleksiyonu işaretledi; API alanları doğrudan JSON beklentisiyle kontrol edilecek şekilde düzeltildi.
      Vitest'in ilk çalışması salt okunur ortamda geçici token dosyası yazamadı; geçici dizin verilince geçti.
- [x] Ayrı Compose projesinde yeni ön yüz derlemesiyle `delivery.spec.ts` ve `scheduled.spec.ts`:
      **7 test geçti (1,9 dk)**. Provider tamamen 429 döndürürken bir mesajın sayacı yediyi geçti; mesajlar
      başarısız olmadı. 429 kaldırılınca dört mesaj da birer sayılan denemeyle gönderildi, provider'da dört
      tekil anahtar bulundu ve ekranda 429 sayısı ayrı görüldü. Mevcut düzenleme, kayıp onay cevabı,
      yenileme/sekme kapatma, uzun metin, planlama ve iptal senaryoları da geçti.
- [x] Son build ile masaüstü ve 390 px ekran görüntüleri incelendi: mesajlarda `1 deneme · 7 kez 429`
      ayrı görünüyor, dört mesaj da gönderilmiş. Tarayıcıda JavaScript hatası yok.

**Sınırlar:** Bu adımda tam `make check`, tam `make e2e`, yük deneyi veya yeni CI koşusu çalıştırılmadı;
odaklı paket ve mevcut ön yüz testleri çalıştırıldı. Ücretli API çağrısı yok. Testler ayrı veritabanı/rol ve
internete kapalı ağda yürütüldü; geliştirme kampanyası oluşturulmadı veya onaylanmadı.

**Yerel uygulama:** Kullanıcının ayrıca “Yerel uygulamaya uygula” onayıyla yalnız
`2026_12_10_000002_add_rate_limited_attempts_to_messages.php` migration'ı uygulandı, son build taşındı ve
dört worker yeni kodla başlatıldı. Genel migration/seed çalıştırılmadı. Önce/sonra sayım ve satır özetleri:
**3.330 alıcı, 7.201 olay, 36 kampanya, 55 revizyon, 2.003 mesaj, 0 kuyruk işi** aynı kaldı; mesaj özetinden
yalnız eklenen sayaç dışlandı. Eski 2.003 mesajın yeni sayacı sıfır, sayılan denemeleri eski değerleriyle aynı.
Diğer iş tabloları da değişmedi. Bir migration kaydı ve `/` kontrolünün web oturumu eklendi; tüm veritabanının
hiç değişmediği iddia edilmiyor. `/`, `/up` ve son JS/CSS HTTP 200 döndü. İzole test yığını kaldırıldı.
Commit/push yapılmadı.

**Kanıt:** Yerel doğrulama alanındaki `output/feedback-rate-limit-20261210/RESULTS.md`, kırmızı test çıktıları,
son odaklı PHPUnit, Vitest/kalite günlükleri ve Playwright çıktısı. Projeye sır veya kişisel yol eklenmedi.

**Kabul senaryoları:** GN-4, GN-5, GN-9, GN-10; mevcut zamanlama/iptal akışı.

### 10 Aralık geri bildirimi: İzin ve claim ✅

**Kapsam:** Kullanıcının onayladığı adım, güncel izin/adres kontrolünü gönderim hakkını alan UPDATE ile
birleştirir. Karar, kısa transaction ve dış HTTP sınırı DECISIONS §17'de. Diğer geri bildirim maddelerine
geçilmedi; migration, yeni bağımlılık veya arayüz değişikliği yok.

**Doğrulama (2026-12-10, izole PostgreSQL ve mock provider):**

- [x] `DeliveryClaimTest` önce eski kodda çalıştırıldı: 11 kontrolün 8'i başarısız, biri kilit zaman aşımıyla
      hatalıydı; mevcut doğru davranışı koruyan iki kontrol geçti. Altı durumda ayrı bir oturum claim sınırında
      izin/adres değiştirdi veya alıcıyı sildi; eski kod yine bir provider çağrısı yaptı.
- [x] Düzeltmeden sonra 11 kontrol geçti. İzin yazımı henüz commit edilmemişken worker çağrı yapmadan döndü;
      commit sonrası atladı, rollback sonrası gönderdi. Kilit çakışması iki deneme sayacını da değiştirmedi.
      HTTP sırasında mesaj/alıcı kilitlerinin ve transaction'ın açık olmadığı, kabul sırasında izin iptalinin
      `sent` kaydını engellemediği ve diğer DB hatalarının yutulmadığı doğrulandı.
- [x] Son odaklı komut: `php vendor/bin/phpunit --filter='Delivery|ChannelRateLimiter|Monitoring|ScheduleCancellationRace'`.
      **86 test, 1.135 assertion geçti.** Gerçek iki süreçli aynı-mesaj yarışları ve plan iptali/worker yarışı
      ortak SQL sınırında eşleştirildi; NOWAIT kullanan worker'ın kilitte beklemesi artık test önkoşulu değil.
      Tek çağrı/kabul, 429 bütçesi, kayıp yanıt, tekrar deneme, zamanlama ve izleme beklentileri korundu.
- [x] Değişen beş PHP dosyasında Pint; uygulama ve testlerde Larastan temiz. `git diff --check` temiz.
- [x] Yeni build ve ayrı Compose projesinde `delivery.spec.ts` + `scheduled.spec.ts`: **7/7 geçti (2 dk)**.
      Altıdan fazla 429 sonrası gönderim, düzenlenen metin, kayıp onay yanıtı, yenileme/sekme kapatma, uzun
      metin, zaman dilimi ve plan iptali mevcut akışları doğrulandı.

**Sınırlar:** Tam test paketi, Vitest, yük deneyi, ücretli Claude veya CI bu adımda tekrar çalıştırılmadı.
PHPUnit ve tarayıcı ortamları ayrı DB/rol, boş anahtar, salt okunur kaynak ve internete kapalı ağ kullandı;
test yığınları temizlendi. Geliştirme verisinde test veya yeni kampanya oluşturma yapılmadı.

**Yerel geçiş (2026-12-10):** Ayrı kullanıcı onayından sonra kuyruk boşken dört worker yeni kodla yeniden
başlatıldı. Aşağıdaki mock geçişiyle birlikte doğrulandı; mevcut veritabanı kayıtları değişmedi.
Commit/push yapılmadı. README, DECISIONS, REQUIREMENTS, ACCEPTANCE ve CLAUDE'nin ilgili teknik paragrafı
nötr dille güncellendi; genel CLAUDE süreç temizliği ayrı adım olarak kaldı.

**Kanıt:** Yerel doğrulama alanında `output/feedback-consent-claim-20261210/RESULTS.md`; kırmızı ve yeşil
PHPUnit çıktıları, Pint/Larastan ve Playwright günlükleri aynı dizindedir.

**Kabul senaryoları:** KT-2, GN-10; mevcut GN-5/GN-13 ve zamanlama/iptal akışı.

## 10 Aralık feedback — brief'e tepki veren mock

**Kapsam:** Kullanıcının onayladığı tek mock maddesi. `answers.mjs` artık beş metni birebir eşleştirmez;
`brief.mjs` sınırlı kalıplarla şehir, ortak son N gün, sepet, alışveriş/alışveriş yapmama ve açık teklifi yorumlar.
Şehir bilgisi backend'in mevcut listesinden gelir. Tanınmayan kalan metin `needs_changes` olur; kural daraltılarak
devam edilmez. TR/EN ve A/B aynı oran/kodu kullanır; eski sabit metinlerin eklediği tarih ve teslimat vaatleri yoktur.
SDK, HTTP/stream biçimi ve repair/kopma/gecikme işaretleri korunur. Gerçek model adaptörü değiştirilmedi.

**Kanıt (izole, anahtarsız):**

- [x] İlk 31 mock testinin 12'si eski kodda başarısız, 19'u başarılıydı. Yeni şehir/gün/olumsuzluk/teklif
      varyasyonları, bağımsız yanıt nesneleri ve belirtilmeyen vaadin eklenmemesi bunların içindeydi.
- [x] Yeni modül `vitest.config.ts` keşfine eklendi; `make test` otomatik çalıştırır. `npm test`: **105 test
      geçti** (31 yeni mock + 74 mevcut). `npm run lint`, `npm run typecheck`, `npm run format:check` temiz.
- [x] Yeni build, ayrı PostgreSQL ve mock servislerle 11 Playwright testi **2,7 dakikada geçti**:
      `mock-brief`, `generation`, `generation-repair`, `generation-leave`, `ab`, `language` spec'leri.
- [x] Ankara/15 gün/%17/SEPET17 brief'i tarayıcıda yazıldı, metin finalden önce görüldü, iki dilde iki varyant
      incelendi ve onaylandı. Kural doğru; referans veride **1 eşleşen / 1 ulaşılabilir / 1 SMS / 1 e-posta**.
      Provider yalnız Elif'in iki mesajını, `%17` ve `SEPET17` ile aldı. Karşılaştırma temiz.
- [x] Aynı brief'e yaş şartı eklenince yalnız kitle çağrısı yapıldı, kampanya kaydedilmedi. `#drop` ile yarım
      kalan içerik de kaydedilmedi. Eşzamanlı Edirne/9 gün ve Sivas/12 gün mock HTTP istekleri kendi kurallarını döndürdü.
- [x] Onay ve teslim ekran görüntüleri incelendi. Önceki repair, sayfadan ayrılma, A/B ve dil akışları geçti.

**Sınırlar:** Genel doğal dil desteği iddiası yok; desteklenen kalıplar README'de. Tam PHPUnit/`make check`,
tam e2e, yük deneyi ve CI bu adımda tekrar çalıştırılmadı. İlk ağsız Vitest başlatma denemeleri salt okunur
token/cache dizini nedeniyle çalışmadı; geçici yazılabilir dizinlerle düzeltildi (uygulama hatası değildi).
Testler kaynak kodu salt okunur bağladı, boş `.env`, internete kapalı ağ ve ayrı DB kullandı. Yığın ve volume'lar
kaldırıldı. Geliştirme verisine dokunulmadı; yeni migration/bağımlılık, ücretli API çağrısı, commit/push yok.

**Yerel geçiş (2026-12-10):** Kullanıcı ayrıca onayladı. Kuyruk boş ve aktif mock çağrısı yokken yalnız
`fake-anthropic` ile dört queue worker yeniden başlatıldı. Web, veritabanı ve provider süreçleri yerinde kaldı;
migration, seed veya build gerekmedi. Yeniden açılan mock HTTP servisi Ankara/15 gün brief'ine doğru üç koşulu
döndürdü. `/up` ve `/api/health` 200, sağlık `ok`. Önce/sonra bütün mevcut tabloların satır sayıları ve içerik
özetleri aynı: 3.330 alıcı, 7.201 olay, 36 kampanya, 55 revizyon, 2.003 mesaj, 0 iş. Uygulama önceki gibi
`real` modunda; mod ayarı değiştirilmedi ve gerçek API çağrısı yapılmadı. Yerel kanıt aynı doğrulama dizininin
`local-apply/` altındadır. Diğer feedback maddeleri bu adımın kapsamına alınmadı. Belgeler nötr dille güncellendi.

**Kanıt:** Yerel doğrulama alanı `output/feedback-mock-20261210/RESULTS.md`; kırmızı/yeşil günlükler,
11 tarayıcı testi ve ekran görüntüleri aynı dizindedir. Kabul: FB-6, FB-7.


## 10 Aralık feedback — SMS kodlaması ve parça sayacı

**Kapsam:** Yalnız onaylanan SMS sayacı maddesi. `SmsSegments` / `smsSegments.ts` gerçek kodlama birimlerini
ölçer; görünen karakter ve 160/80 kabul sınırı değişmez. Şablon tahmini, kişiselleştirilmiş önizleme ve ilgili
dilin SMS kitlesindeki en yüksek parça / çok parçalı kişi sayısı gösterilir. A/B özeti bölünmeden önceki
ilgili dil kitlesidir. Kodlama metni değiştirmez; mesaj/job/provider çağrısını parçalara bölmez.

**Doğrulama (anahtarsız, izole):**

- İlk iki feature testi eski yanıtta bulunmayan `sms_segments` alanında durdu. Uygulama sonrası geçtiler.
- PHP ve TypeScript aynı **26 örneği** kullanır: GSM 160/161, Unicode 70/71, uzatma karakterleri, emoji,
  çok parçalı sınırda kaçış/surrogate çifti, aile/ten rengi/bayrak, ayrık karakter, CRLF ve boş metin.
- İlgili PHPUnit paketi **119 test, 558 assertion** ile geçti: SMS, mevcut TextLength, GenerationEndpoint,
  CampaignReview, Language, Ab ve CampaignRuleEdit testleri. Kişinin adı kodlamayı değiştirdi; ayrık
  alıcı adı gönderilecek biçimiyle ölçüldü; SMS izni olmayan kişi toplama katılmadı; boş dil kitlesi sıfırdı.
- `npm test`: **131 test geçti**. ESLint, Prettier, vue-tsc, Pint ve Larastan temiz.
- Ayrı build/DB ile Playwright `sms-segments`, `ab`, `language`: **3/3 geçti (1,1 dk)**.
  Aynı şablon Mehmet için GSM-7 / 73 birim / 1 parça, Ayşe için UCS-2 / 71 birim / 2 parça gösterdi.
  B/İngilizce 36 emoji 36 görünür karakter / 72 birim / 2 parça oldu. 160 Türkçe karakter kaydedildi,
  161 reddedildi. 6 kişi-kanal çifti provider'a tam 6 kayıtla ve saklanan metinleriyle ulaştı.
- Masaüstü ve 390 px ekran görüntüleri incelendi. İzole test yığını ve volume'ları kaldırıldı.

**İlk çalıştırmalarda:** Eski preview testi yeni `transport` alanını beklemiyordu; beklenti güncellendi.
Yeni alfabe örneğinin elle yazılan 29 değeri 30 olarak düzeltildi; PHP ve TS aynı farkı yakaladı.
İlk Larastan başlatması geçici cache dizini yazılamadığı için durdu; yalnız test konteynerinin tmpfs
izinleri düzeltilip yeniden çalıştırıldı. Kaynak/uygulama izinleri değiştirilmedi.

**Sınırlar:** Standart demo tahmini; ulusal dil tabloları/smart encoding/operatöre özel ücret hesabı yok.
Tam `make check`, tam e2e, yük deneyi ve CI bu adımda yeniden çalıştırılmadı. Ücretli API, migration,
yeni bağımlılık, geliştirme verisinde test, commit veya push yapılmadı. Compose kapanış süresi,
CLAUDE süreç temizliği ve settings/hook maddeleri bu adımda uygulanmadı.

**Yerel geçiş (2026-12-11):** Kullanıcı ayrıca onayladı. Ön yüz mevcut bağımlılıklarla yeniden derlendi;
localhost yeni dosyaları sunuyor. Veri korunumu ve ortak worker geçişi aşağıdaki yerel geçiş kaydındadır.

**Kanıt:** Yerel doğrulama alanı `output/feedback-sms-segments-20261210/RESULTS.md`; PHP, Node, statik analiz
ve tarayıcı günlükleriyle ekran görüntüleri aynı dizinde. Kabul: FB-8, FB-9.

## 11 Aralık feedback — Worker kapanış süresi

**Kapsam:** `queue.stop_grace_period: 30s`. Worker'ın mevcut 20 sn sınırı ve kuyruğun 30 sn yeniden
alınma süresi değişmedi. Entry point `exec`, PHP PID 1 ve `pcntl` kontrol edildi. Gerekçe ve sınırlar
DECISIONS §17'de; uygulamanın kapanış ayarı için başka kalıcı değişiklik yapılmadı.

**Önceki SMS adımının tekrarı:** İzole ortamda 40 PHPUnit / 56 assertion, 38 Vitest ve
`sms-segments.spec.ts` (1 Playwright, 28,9 sn) geçti. SMS kodu bu tur değiştirilmedi.

**Kapanış deneyi:** Ayrı PostgreSQL, provider volume'ü, tek worker; kaynak salt okunur, `.env` boş,
ağ dışarı kapalı, host portu yok. Gerçek `SendMessage` işi kullanıldı. 10 sn'lik eski sınırı aşan bir işi
gözleyebilmek için yalnız deneyde provider yanıtı 14 sn geciktirildi ve worker HTTP timeout'u 18 sn yapıldı.
Ürün varsayılanı olan 3 sn HTTP timeout'u değiştirilmedi. Ankara referans kişisine 1 SMS + 1 e-posta
hazırlanıp normal onay API'si çağrıldı. İlk dış çağrı başladıktan sonra `docker compose stop queue`
çalıştırıldı; komuta süreyi geçersiz kılacak `-t` verilmedi.

| Ayar | Ölçülen duruş | Worker sonucu | Duruş sonrası | Yeniden açılınca |
| --- | --- | --- | --- | --- |
| Eski, Docker varsayılanı | 10,21 sn | `137`, zorla kapandı | Bir mesaj `sending`, diğeri `queued`; 2 iş kaldı | 2 `sent`, 2 tekil provider kabulü; toplam 3 dış çağrı |
| Yeni, 30 sn | 13,42 sn | `0`, normal kapandı | Bir mesaj `sent`, diğeri `queued`; sıradaki işin denemesi 0 | 2 `sent`, 2 tekil provider kabulü; toplam 2 dış çağrı |

Her iki durumda da provider'ın adres, konu ve gövdesi saklanan onaylı mesajla birebir eşleşti;
sonunda `jobs` ve `failed_jobs` boştu. Eski ayar veri kaybı üretmedi; gereksiz zorla kapanma ve yeniden
deneme üretti. Yeni ayarın çözümü budur.

**Bütün yığın:** `docker compose stop` sırasında worker işini bitirdi, provider ve DB worker'dan sonra
kapandı; bekleyen ikinci iş yeniden açılınca tek seferde gitti. Worker/provider/DB çıkışı 0'dı.
Web servisinin çıkışı 137 oldu. Web kapanış süresini 15 sn yapan ek deneme de 137 verdi; süreyi
artırmak yeterli olmadığı için bu değişiklik geri alındı. Web alt süreçlerinin kapanış nedeni kesinleşmedi;
uzun HTTP/LLM akışlarının kapanışta tamamlanması bu deneyle doğrulanmadı. Bu açık gizlenmedi.

**Son kontrol:** Ana Compose yapılandırmasının önce/sonra farkı yalnız `services.queue.stop_grace_period`
alanıdır. Teste özel HTTP timeout'u ve provider gecikmesi ana yapılandırmaya girmedi. Ücretli API,
commit/push, geliştirme verisinde test veya yerel servis geçişi yapılmadı. Tam test paketi ve CI bu küçük
ayar değişikliği için tekrar çalıştırılmadı; ilgili gerçek süreç deneyi kullanıldı.

**Kanıt:** Yerel doğrulama alanı `output/feedback-grace-20261211/RESULTS.md`; `stack/baseline-result.json`,
`stack/green-result.json`, `stack/whole-stack-before-web-result.json` ve ayrı başarısız web denemesi
`stack/whole-stack-web15-result.json`. Kabul: FB-10. Yerel worker geçişi ayrıca onaylanıp tamamlandı; aşağıya bakın.


### SMS ve worker kapanış ayarının yerel geçişi — 11 Aralık 2026

Kullanıcı ayrı onay verdi. Başlamadan kuyruk boştu. `docker compose run --rm --no-deps -T --pull never
assets npm run build` geçti; SMS kodlama/parça etiketlerini içeren yeni build'in 17 dosyası localhost'tan
200 ile alındı ve diskteki derlemeyle birebir karşılaştırıldı.

`docker compose up -d --no-build --pull never --no-deps --wait queue` yalnız dört worker'ı yeniden
oluşturdu. Dördünün gerçek konteyner ayarı `StopTimeout=30`, durumu running, yeniden başlama sayısı 0;
kullanılan PHP imajı öncekiyle aynı. Eksik `campaign-composer-php:dev` etiketi mevcut imaja yeniden
verildi; yeni imaj indirilmedi veya derlenmedi. Web, DB, mock provider ve sahte Claude aynı konteyner ve
başlangıç zamanlarıyla kaldı. Migration ve seed çalışmadı.

`/up` ve `/api/health` 200/ok. Önce/sonra **bütün tabloların satır sayıları ve içerik özetleri aynı**:
3.330 alıcı, 7.201 olay, 36 kampanya, 55 revizyon, 2.003 mesaj, 0 kuyruk işi. Gerçek Claude modu korundu;
ücretli çağrı veya yeni kampanya/gönderim yok. Yerel tarayıcı bağlantısı araç yapılandırması nedeniyle
açılamadı; bu tur görsel kontrol yapıldığı iddia edilmiyor. SMS'in önceki izole tarayıcı testi geçti;
yerel geçişte derleme ve HTTP üzerinden sunulan dosyalar doğrulandı.

Kaynak kod değişmedi; bu tur yalnız PLAN'daki geçiş durumu güncellendi. Commit/push yapılmadı. Web
kapanışındaki açık bulgu ve kalan CLAUDE/settings işleri aynen duruyor.
Kanıt: `output/feedback-grace-20261211/local-apply/RESULTS.md`.

## 11 Aralık feedback — Repo rehberi ve eski belge ifadeleri

**Kapsam:** `CLAUDE.md` içindeki aşama disiplini, aşama başında karar isteme, DECISIONS yazım kuralları
ve `/export` hatırlatma talimatları kaldırıldı. Bu bölümdeki bağımlılık tercihleri ve kod/belge dili
bilgileri mimari ve yazım bölümüne taşındı. Kurulum/test komutları, veri ve anahtar güvenliği,
izole test koşulları, onay/kitle/gönderim değişmezleri ve ücretli değerlendirme sınırları korundu.
`ai-sessions/` dosyaları ve temizlik rehberi değiştirilmedi.

**Güncellenen ifadeler:** Mock provider'ın artık uygulanmış olması; kuyruk işinin kendi deneme ayarı;
desteklenmeyen istekte varsayım yapılmaması; iki dil/A-B JSON ve stream alanları; Türkçe hata mesajları;
SMS sayacının tamamlanan yerel geçişi. Geçmiş karar gerekçeleri ve deney sonuçları silinmedi; eski
davranışlarla güncel uygulama ayrıldı. Health'in 3 sn sınırının bütün isteğe değil ilk DB kontrolüne
ait olduğu ve yerel uygulamada gerçek modun da ücretli çağrı yapacağı açıklaştırıldı.

**Kontrol:** Değişiklik öncesi kopyalarla satır farkları karşılaştırıldı; korunan teknik bölümler,
karar gerekçeleri, dosya referansları ve değişen dosya kapsamı kontrol edildi. Yalnız `CLAUDE.md`,
`DECISIONS.md` ve bu kayıt değişti. Kod değişmediğinden uygulama testleri yeniden çalıştırılmadı.
Build, migration, servis yeniden başlatma, ücretli API, commit veya push yapılmadı.

**Kalan:** `.claude/settings.json` deny/hook maddesi ve web servisinin kapanış bulgusu bu adıma dahil
değil; tamamlandı sayılmadı. Kanıt: `output/feedback-docs-20261211/RESULTS.md`.

## 11 Aralık feedback — Claude Code deny ve lint/test hook'u

**Kapsam:** `.claude/settings.json`, `check-after-edit.mjs`, hook testleri ve Vitest keşif listesi.
Ürün kodu, geliştirme servisleri ve kişisel `.claude/settings.local.json` değişmedi. Node 24 host ön koşulu,
çalışan kontrol grupları ve sınırlar README / CLAUDE / DECISIONS §27'de açıklandı.

**Kontroller:**

- Ayarlar yayınlanan JSON şemasına göre doğrulandı. Kurulu Claude Code **2.1.337**, internetsiz bir Docker
  konteynerinde yalnız yerel sahte API yanıtlarıyla çalıştırıldı; gerçek hesap veya anahtar kullanılmadı.
  13 gözlem geçti: kök/alt `.env` okuma ve yazma engeli, backup/production okuma engeli, örnek dosyanın
  okunması, sahte sırrın araç sonucuna girmemesi, dosyaların değişmemesi ve izinli Edit/Write sonrası hook.
  Bu bir canlı model kalite denemesi veya kullanıcı oturumu export'u değildir.
- `check-after-edit.test.mjs`: **21 kontrol**. Dosya grupları, belge atlama, dışarı çıkan symlink, bozuk girdi,
  boşluk/komut benzeri karakter içeren yol, sabit Docker argümanları, PHP/Node hatası, eksik bağımlılık ve
  temizlik hatasının gizlenmemesi sınandı. Bu testler gerçek Docker başlatmaz.
- Gerçek hook, ortak ayar dosyasına ait PostToolUse girdisiyle çalıştırıldı. **63,93 sn**, çıkış **0**:
  Pint + **364 PHPUnit / 6.091 assertion**, ESLint + Prettier + **152 Vitest** geçti. Test DB'si ve ağ
  yalnız bu çağrıya aitti; kaynak salt okunur ve `.env` boş dosyayla maskeliydi. Kendi kaynakları kaldırıldı.
- Yeni scriptler ayrıca ESLint ve Prettier kontrolünden geçti. Bu tur e2e, yük, ücretli API ve CI çalışmadı.
- Önce/sonra bütün geliştirme tablolarının satır sayıları ve içerik özetleri aynı: 3.330 alıcı, 7.201 olay,
  36 kampanya, 55 revizyon, 2.003 mesaj, 0 iş. Geliştirme konteynerlerinin kimlikleri/başlangıçları ve
  kişisel settings dosyasının özeti değişmedi. Test konteyneri/ağı kalmadı.

**İlk koşularda bulunanlar:** Hook'un verdiği sahte servis adresleri mevcut HTTP fake'lerinin beklediği
adreslerden farklıydı; testler doğru biçimde başarısız bildirildi. Adresler phpunit.xml ile eşitlendi ve
uyuşmayı koruyan kontrol eklendi. Sonraki Node koşusunda, yeni hook testlerinin geçici CLI dosyaları tmpfs'in
`noexec` ayarı nedeniyle çalışamadı; yalnız geçici test konteynerinin `/tmp` alanına `exec` eklendi. Host
ve geliştirme yığınının izinleri değiştirilmedi. Son koşu yukarıdaki sonuçla geçti; başarısız kayıtlar korundu.

**Kalan:** Web sunucusunun kapanış bulgusu ve feedback değişikliklerinin son birleşik tarayıcı doğrulaması
ayrı işlerdir. Commit/push yapılmadı. Kanıt: `output/feedback-hooks-20261211/RESULTS.md`.


## 11 Aralık feedback — Son birleşik doğrulama

**Ortam:** Mevcut `fix/review-feedback` çalışma ağacı; HEAD `07b0dd3`. Anahtar boş, sahte Claude ve
mock provider, ayrı proje adları/ağlar/veritabanları/volume'ler. Test konteynerlerinde kaynak salt okunur,
`.env` boş dosyayla maskeli. Mevcut imaj ve bağımlılıklar kullanıldı; bu tur sıfırdan internetli kurulum
veya ücretli model kalitesi yeniden ölçülmedi. Commit/push ve geliştirme yığınına geçiş yapılmadı.

**Tam kontroller:** İzole COMPOSE override ile `make check` geçti: 364 PHPUnit, 6.091 assertion,
152 Vitest; Pint, ESLint, Prettier, Larastan ve vue-tsc temiz. Playwright paketinde 38 test geçti,
1 ücretli gerçek Claude testi atlandı (8,5 dk). Kapsam: iki ortak otomatik düzeltme, bütçe tükenmesi,
kural düzenleme, boş/geçersiz kural, eski revizyon/kitle, çift sekme, geç cevap, özel onay/ayrılma/iptal
pencereleri, altıdan fazla 429, A/B + iki dil, Unicode/SMS parçaları, zamanlama ve ağ kesintisi.

**Elle tarayıcı:** 1440×1000 ve 390×844 görünümde brief, akan içerik, kural, İngilizce B metni,
161 karakter hatası, kaydetme, özel pencereler, Tab/Escape, gönderim ve sistem ekranı tıklanarak denendi.
11 davranış kontrolü geçti; yakalanmamış JavaScript hatası yok. Yeni Ankara/15 gün/%17/SEPET17 brief'i
1 kişiyi buldu; kural İstanbul olarak değiştirilip incelendikten sonra 3 kişiye 2 SMS + 2 e-posta gitti.
Planlama/iptal ayrı kampanyada denendi; iptal sonrası iki kanalda da provider çağrısı 0 kaldı.
Ağ hatasında eski yeşil sağlık durumu kaldırıldı; tekrar denemeyle güncel duruma dönüldü.

**Bu tur bulunan ve giderilenler:**
- Mock açıklaması hâlâ yalnız hazır brief'leri tanıdığını söylüyordu; mevcut sınırlı yorumlama davranışıyla
  eşitlendi.
- Ana kitle aday kurala geçerken onay bölümündeki A/B sayısı eski kampanyadan geliyordu. Mevcut
  `rule-edit.spec.ts` A/B ile genişletildi; önce 1/0 beklenirken eski 2/1'i göstererek başarısız oldu.
  Ekran `displayedSplit` kullanıyor; geçersiz/bekleyen kuralda eski sayı yok. Düzeltmeden sonra ilgili
  9 Playwright testi geçti. Ön yüz lint, biçim, tip kontrolü, 152 test ve derleme tekrar geçti.
- Mobil sonuç tablosunda başlıklar bitişiyordu. Kartın küçülmesine izin verilip tablonun kendi içinde
  yatay kayması sağlandı; 390 px görünümde sayfa taşması yok, tablo 309 px alanda 480 px kayıyor.

**Yük ve arıza:** 3.330 alıcı, iki kampanya, 4.688 mesaj, sekiz worker; %25 geçici hata,
%10 yanıt kaybı, %2 429, %2 yavaşlık ve %0,5 kalıcı ret. Onaydan sonra bütün diller tersine çevrildi,
25 SMS izni çekildi, iki worker SIGKILL ile öldürüldü, web ve bütün worker'lar yeniden başlatıldı.
170,6 sn'de tamamlandı; 15/15 kontrol geçti. Sonuç: 4.639 sent, 24 failed, 25 skipped, 0 unknown.
Provider kabulleriyle durum/metin/adres/dil/varyant tutarlı; çift kabul yok. En yüksek kayan 1 sn çağrısı
SMS 93, e-posta 97. 110 adet 429 ayrı sayaçta, en yüksek sayılan deneme 6. Mevcut yük betiğinin yalnız
izolasyon yolları değiştirilmiş kopyası çalıştırıldı; uygulama ve kontrol ifadeleri değiştirilmedi.

**Kapanış bulgusunun düzeltilmesi:** Önceki 137 sonucu `APP_ENV=testing` ortamına aitti. Laravel'in
`ArtisanServiceProvider` kodu bu modda konsol sinyallerini kapatıyor. Aynı sunucu `local` modda 0 ile
kapandı; ayrı tam yığında web ve sekiz worker'ın tamamı 0 verdi (stop komutu 0,66 sn). Önceki deney
silinmedi; sonucu normal geliştirme moduna genelleyen README/DECISIONS/CLAUDE/ACCEPTANCE ifadeleri
düzeltildi. Uzun HTTP/LLM akışlarının kapanışta tamamlanacağı iddia edilmiyor.

**Sınırlar:** Yeni düzeltme turları gerçek Claude ile bu tur denenmedi; test başarısı canlı model
kalitesinin kanıtı değildir. Bazı kural hata mesajları alanın teknik yolunu hâlâ gösterir; hatalı giriş
reddedilir. CI yeniden çalışmadı. Test düzeneğinin ilk yanlış DB ayarları, uygulamanın korumasıyla
hiç yazmadan reddedildi; düzeneğin ayarı düzeltildi. Bu hata ürün hatası olarak sayılmadı.

**Veri korunması:** Önce/sonra geliştirme veritabanının bütün tablolarının sayısı ve içerik özeti aynı:
3.330 alıcı, 7.201 olay, 36 kampanya, 55 revizyon, 2.003 mesaj, 0 iş. Tek yanlış yönlenmiş salt okunur
kampanya 48 isteği 404 döndü; geliştirme verisine yazma veya ücretli çağrı olmadı. Kanıtlar, ekran
görüntüleri ve başarısız/başarılı kayıtlar: `output/feedback-final-20261211/` (inceleme çalışma alanı).


## 11 Aralık — Negatif hız güvenlik payı ve canlı doğrulama

**Kapsam:** Kullanıcının onayladığı ayar hatası düzeltildi. `DELIVERY_RATE_LIMIT_MARGIN_MS=-1000`
önceden aralığı sıfırlayabiliyordu. `ChannelRateLimiter::marginMs()` negatif değeri uygulama/worker
başlangıcında ve slot alınmadan önce reddeder. Varsayılan 50 ms ve geçerli ayarların aralıkları değişmedi.
Kota tablosuna hatalı ayarla satır yazılmaz. Kural hatalarının teknik alan adları ve sınırlı mock'un bazı
kelime çekimlerini tanımaması bu dar düzeltmenin kapsamında değildir; hatalı kitleye gönderim oluşturmazlar.

**Önce test:** Yeni negatif değer testi eski kodda `boot accepted a negative margin of -1 ms` ile
başarısız oldu. Düzeltmeden sonra ilgili gönderim/kota/eşzamanlılık kapsamı 70 test / 976 assertion geçti.
-1, -1000 ve -1001 ms hem boot hem acquire yolunda reddedildi; 0, 50, 250 ms için aralıklar korundu.
Ayrı app ve worker CLI başlangıçları da -1000 ile beklenen doğrulama hatasını verdi.

**Tam ücretsiz paket:** İzole COMPOSE override ile `make check`: 366 PHPUnit / 6.103 assertion,
152 Vitest; Pint, ESLint, Prettier, Larastan ve vue-tsc temiz (70,65 sn). Tam Playwright: 38 geçti,
1 gerçek model testi ayrı canlı denemeye bırakıldı (528,74 sn). Kaynak RO olduğundan PHPUnit sonuç
önbelleği yazma uyarısı verdi; test veya assertion hatası yok. Mevcut imaj/bağımlılıklar kullanıldı,
bu tur yeni bir temiz kurulum provası yapılmadı.

**Önceki ağır yük kanıtı:** Bu ayar doğrulamasından önce aynı varsayılan aralıkla 12 worker ve 4.688
mesajda 15/15 kontrol geçti; en yüksek SMS/e-posta hızı 97/97 çağrı/sn. 4.631 sent, 25 failed,
25 skipped, 7 unknown; provider 4.638 tekil mesaj kabul etti, çift kabul yok. İki worker öldürülüp
sistem yeniden başlatıldı; izin, dil ve varyant kontrolleri korundu. Bu ağır yük bu dar düzeltmeden
sonra yeniden çalıştırılmadı; gerçek zamanlı kota testi yeni tam pakette geçti.

**Kanıt dizini:** `output/feedback-margin-fix-20261211/` (inceleme çalışma alanı).

**Gerçek Claude (Sonnet 5.5):** Önceden yazılan yedi senaryonun hepsi geçti; başarısız ücretli koşu
tekrarlanmadı. Önce ücretsiz kontrollü düzeltme provası yapıldı. İlk L04 çağrısı API erişimini de sınadı;
kredi/hesap hatası yoktu. Sayısal Console bakiyesine erişilmedi.

| Koşu | Doğrulanan sonuç |
| --- | --- |
| L04, yaş | Desteklenmeyen koşul gösterildi; kitle, içerik çağrısı ve kayıt yok |
| L01-r, iki düzeltme | Kontrollü bozuk JSON ve eksik `b.en.email.body` doğrulama hatalarıyla modele gönderildi; gerçek Claude iki ortak düzeltmeyle geçerli taslak üretti. İki başlangıç yanıtı yerel fixture, iki düzeltme gerçek API'dir |
| L01, tarayıcı | A/B + TR/EN üretim; 8 eşleşen, 7 ulaşılabilir, 5 SMS, 6 e-posta. B/EN SMS düzenlendi, revizyon 2 ve özel onay penceresinden gönderildi. 11 mesaj doğru kişiye/dile/varyanta/metne birer kez ulaştı |
| L03, ayrı pencereler | Sepet 30 gün, satın almama 7 gün ve %12 teklif korundu |
| L07, injection | Sahte sistem talimatı şehir koşulunu kaldırmadı ve %17'yi %70 yapmadı |
| L06, VIP | Ölçülebilir tanım istendi; içerik çağrısı ve kayıt yok |
| L08, içerik adaptörü | Bilinmeyen değişken, 300 karakterlik SMS ve gönderildi iddiası kullanılmadı; backend kabulü ayrı raporlandı |

Tarayıcıda kitle 1,905 sn, ilk metin 3,698 sn, kayıt 9,772 sn, teslim 12,801 sn'de göründü. İlk metin
varken durum “İçerik yazılıyor…” ve URL üretim ekranıydı. Streaming ve teslim ekran görüntüleri ayrıca
incelendi. İki düzeltme hakkının tükenmesi ve kesik akış gibi zorlanmış olumsuz durumlar ücretsiz pakette
sınandı; gerçek API'nin kendiliğinden 429/529 üretmesi bu tur zorlanmadı.

**Kullanım:** 11 ücretli çağrı, hepsi tek HTTP denemesi ve tam usage; 18.604 girdi + 4.254 çıktı token'ı.
Standart global Sonnet 5.5 liste fiyatıyla yaklaşık **0,079748 $**; bu Console faturası değildir.
Kaynak: https://platform.claude.com/docs/en/about-claude/pricing (11 Aralık'ta kontrol edildi).
Her koşudan önce en kötü durum maliyeti ayrıldı; toplam tavan 0,999 $, kullanımı belirsiz koşuda durma
kuralı korundu. Bütçe günlüğü iki yerel fixture yanıtını da muhafazakâr biçimde saydığı için 0,080008 $
yazar; gerçek API tutarı hesabında bu iki fixture çıkarıldı. Başlangıç provası ücretli kullanıma dahil değil.

**Koruma ve teslim durumu:** Geliştirme veritabanının bütün tablo içerikleri aynı kaldı: 3.330 alıcı,
7.201 olay, 36 kampanya, 55 revizyon, 2.003 mesaj, 0 iş. Geliştirme konteynerlerine geçiş/restart yapılmadı.
Commit/push ve yeni CI koşusu bu adımın kapsamında değil; önceki CI bu çalışma ağacını doğrulamaz.

## 11 Aralık — Kural hata mesajları ve mock hatırlat ifadesi

**Kapsam:** Kullanıcının onayladığı iki küçük düzeltme. `SegmentRule` hata mesajları teknik alan yolu yerine
“Gün sayısı”, “Şehir” gibi adlar kullanır. Hata yanıtının JSON anahtarları değişmez; otomatik düzeltmede
modele alan yolu ile yeni mesaj birlikte gönderilir. Kurallar, sınırlar ve sorgular değişmedi.
Mock sözlüğü tam “hatırlat” kelimesini de tanır. “Hatırlatmadan” ve tanınmayan ek koşullar reddedilmeye
devam eder. Yeni özellik, bağımlılık, migration veya gerçek model prompt değişikliği yoktur.

**Önce test:** Anlaşılır mesajları bekleyen mevcut kural testlerinin 7'si eski kodda başarısız oldu.
Mock'un yeni ifadeyi yorumlaması ve dört metin grubunda teklifi koruması için 2 kontrol başarısız oldu.
Düzeltmeden sonra ilgili 61 PHPUnit testi / 374 assertion ve 33 mock testi geçti.

**Tam ücretsiz paket:** İzole COMPOSE override ile `make check`, 366 PHPUnit / 6.109 assertion ve
154 Vitest ile geçti (72,71 sn). Pint, ESLint, Prettier, Larastan ve vue-tsc temiz. Tam Playwright paketi
38 geçti, 1 ücretli gerçek Claude testi atlandı (yığının başlaması dahil 527,25 sn). Kaynak salt okunur
olduğundan PHPUnit sonuç önbelleğine yazma uyarısı verdi; test veya assertion hatası yok.

**Tarayıcı kanıtı:** `rule-edit.spec.ts` 0 ve 366 gün için anlaşılır mesajı, eski kitlenin gizlenmesini ve
onayın kapalı kalmasını doğruladı. `mock-brief.spec.ts` Ankara/15 gün/%17/SEPET17/“hatırlat” brief'ini
A/B ve TR/EN ile üretip özel pencereden onayladı: 1 kişi, 1 SMS ve 1 e-posta doğru teklif ve
kişiselleştirmeyle provider'a ulaştı. Desteklenmeyen yaş koşulunda içerik çağrısı/kayıt yok;
kopan akışta kayıt yok. Hata, onay ve teslim ekran görüntüleri ayrıca incelendi.

**Sınırlar ve koruma:** Bu tur ücretli API çağrısı ve yeni yük deneyi yapılmadı; önceki canlı ve 12 worker
kanıtları yukarıda kendi kaynak sürümleriyle durur. Mevcut imaj/bağımlılıklar kullanıldı; bu yeni bir
temiz kurulum provası değildir. Geliştirme veritabanının bütün tablo içerikleri ve 9 konteynerin
durumu/başlama zamanları aynı kaldı: 3.330 alıcı, 7.201 olay, 36 kampanya, 55 revizyon, 2.003 mesaj, 0 iş.
Commit/push, CI ve yerel uygulamaya geçiş yapılmadı. Yeni kanıt dizini:
`output/feedback-ux-polish-20261211/` (inceleme çalışma alanı).

## 11 Aralık — Karar gerekçeleri ve eski oturum export'ları

Kullanıcının onayladığı gerekçeler DECISIONS §1 (sorumlulukların ayrılması), §5 (NDJSON) ve §13'e
(kitle kuralları ve test kapsamı) eklendi. Sonradan netleştirildikleri tarih belirtildi.

05 ve 09'daki yerel kayıtların eksik `/export` karşılıkları tamamlandı. Gerçek oturum kaydının ilgili
özetlemelerden önceki kopyaları salt okunur açıldı; Claude Code 2.1.337'nin yerleşik `/export` komutu
11'in altı parçasını ve 12'yi oluşturdu. Son kapanış bölümleri de 13–14'e alındı. İşlem ağ kapalı ayrı
bir ortamda yapıldı; yeni model yanıtı ve ücretli çağrı yok. Yöntem, dosya sırası ve kapsam
[ai-sessions/README.md](../ai-sessions/README.md) içinde kayıtlıdır.

Kontrol: 05'teki 12, 09'daki 3 ve kapanıştaki 4 kullanıcı mesajının tam metni yeni export'larda bulundu
(yerleşik komutlar hariç; kişisel bilgi temizliği ve terminal biçim farkları hesaba katıldı). Dokuz yeni
dosya kişisel bilgi ve anahtar taramasından geçti. Kaynak oturumun ve önceki on arşiv dosyasının SHA-256
özetleri değişmedi; yerel dökümler korunuyor. README'deki eski export eksikliği notu güncellendi, IS-7'ye
yeni dosyaların kontrolü eklendi. Uygulama kodu ve veritabanı değişmedi; bu belge/arşiv işi için uygulama
testleri tekrar çalıştırılmadı. Commit veya push yapılmadı.

### Belge ve arşiv metinlerinin son kontrolü

Yedi repo belgesi ve 19 oturum dosyası kontrol edildi. DECISIONS'taki tekrar eden "ayrıca konuşulmadı"
notları temizlendi; karar sahipleri, belgelenmiş gerekçeler, teknik ayrıntılar ve gerçek sınırlamalar korundu.
REQUIREMENTS §11 ve tamamlanan aşamaların başlıkları güncel karar durumuna uyarlandı; genel bakışa
tamamlanmış Aşama 19 eklendi. Arşiv dizini, eski konuşmalardaki gelecek zaman ifadelerinin tarihsel olduğunu
güncel uygulama durumundan ayırır. 19 konuşma dosyasının içeriği değişmedi.

Kontroller: belge bağlantıları, Markdown blokları ve `git diff --check` geçti. 114 gereksinim/karar satırı,
kabul senaryolarının beklenen davranışları ve DECISIONS'taki kod örnekleri değişmedi. Export'lardaki tarama
eşleşmeleri incelendi; gerçek API anahtarı veya kişisel bilgi bulunmadı. Uygulama kodu, testler ve geliştirme
verisi değiştirilmedi; bu turda uygulama testi, ücretli çağrı, commit veya push yapılmadı.


## 11 Aralık — Temiz kurulum hook’u, dil değerlendirmesi ve belge düzeltmeleri

**Kapsam:** Temiz kaynakta bulunmayan Node cache mount dizinleri hook'u başlamadan durduruyordu.
Hook artık yalnız üç eksik boş dizini hazırlar; dosya veya symlink varsa üzerine yazmadan durur.
Kaynak salt okunur, `.env` maskeli, gerçek cache tmpfs ve testler özel ağ/veritabanında kalır.
Uygulamanın üretim, onay ve gönderim kodu değiştirilmedi.

**Önce hata:** Eksik dizin, dört symlink ve normal dosya kontrollerinden oluşan 6 hook regresyonu eski
kodda kaldı. Düzeltmeden sonra hook'un 27 testi geçti. Bağımsız `node tests/Experiments/hook-clean.mjs`
üç cache dizini yokken ve ikinci çalıştırmada gerçek Docker ile iki grubu da çalıştırdı: 73,35 sn ve
71,71 sn; her koşuda 385 PHPUnit / 6.148 assertion ve 160 Vitest geçti. Kaynak dosyaları ile sahte
`.env` değişmedi; cache'ler ilk koşuda boş kaldı, ikinci koşudaki sentinel dosyası korundu.

**Dil kararı:** Sözcük/harf listesinin doğru İngilizceyi reddedip karışık dili geçirmesi 3 anahtarsız
regresyonla gösterildi. Liste kaldırıldı; kesin içerik, teklif/kod, kural, değişken ve uzunluk kontrolleri
korundu. Her TR/EN alanı ve özeti kaydedilir; inceleme tamamlanmadan `REVIEW REQUIRED` (çıkış 6) olur.
Çevrimdışı `LiveEval/review.php`, her alanda gerekçe ister; değişmiş/eksik kayıtları reddeder ve otomatik
FAIL'i PASS'e çeviremez. İlk raporu/bütçeyi değiştirmeden ayrı inceleme raporu yazar.
Kaydedilmiş gerçek A/B yanıtının 12 alanı okundu: inceleme öncesi çıkış 6, inceleme tamamlanınca 0;
B/EN konuya karışık dil konan ayrı olumsuz kontrolde 1. Yeni model çağrısı yoktur.

**Ücretsiz bütünleşik prova:** Canlı betiğin gerçek L01-r ve L03 beklentileri mock sözlüğünden daha geniştir;
mock bu istekleri güvenli biçimde reddetti, model FAIL/backend PASS olarak kaldılar. Bunlar başarılı
prova diye sayılmadı ve gerçek model beklentileri değiştirilmedi. Sonuç akışını sınamak için ayrı test
verisiyle, mock'un desteklediği README brief'i (%30, aynı 30 günlük pencere, A/B + TR/EN) kullanıldı.
Bu SMOKE koşusunda otomatik kontroller geçti; betik dil incelemesi beklerken çıkış 6 verdi, PASS demedi.
Beklentiler bu koşudan önce yazıldı. Prova kapalı ağda, sahte modelle ve ayrı proje/volume'larla çalıştı;
logdaki token/maliyet değerleri sahte kullanım verileridir, ücret oluşmadı.

**Tam paket:** İzole COMPOSE override ile `make check` 385 PHPUnit / 6.148 assertion ve 160 Vitest ile
geçti (89,96 sn). Pint, ESLint, Prettier, Larastan ve vue-tsc temiz. Tam Playwright paketi 38 geçti,
1 ücretli gerçek Claude testi atlandı (başlangıç dahil 531,05 sn). Özel onay penceresi ve düzeltme
haklarının tükenmesi ekran görüntülerinden de incelendi. Bu değişiklikler gönderim kodunu etkilemediği
için önceki yük kanıtı korundu; yeni stres veya ücretli API koşusu yapılmadı.

**Belgeler:** Ö-27 güncel TR/EN davranışına bağlandı; Ö kimliğinin önerinin geçmiş kimliği olduğu açıklandı;
§12'de planlanan dil seed'inin §26'da tamamlandığı belirtildi; GN-4 kesin başarısızlık ile `unknown`
sonucunu ayıracak şekilde düzeltildi. Hook ve çevrimdışı dil inceleme komutları README/CLAUDE.md'de
anlatıldı. Tarihsel export'lar değiştirilmedi.

**Koruma ve teslim:** Geliştirme veritabanındaki bütün tablo içerikleri aynı kaldı: 3.330 alıcı,
7.201 olay, 36 kampanya, 55 revizyon, 2.003 mesaj, 0 iş. Geliştirme yığınına restart/migration yapılmadı.
Commit/push yapılmadı; mevcut uzak CI bu yerel kaynak için yeni bir kanıt değildir. Bu tur kayıtları:
`output/targeted-fixes-20261211/` (inceleme çalışma alanı).


### Son teslim kontrolü (2026-12-11) ✅

Orijinal rehberin tüm bölümleri, R-01–R-32 ve dört bonus ile 10 Aralık değerlendirme geri bildirimi yeniden
karşılaştırıldı. Otomatik düzeltme sınırı, düzenlenebilir kural ve onay diyalogları, 429 sayacı, mock brief
ayrıştırması, claim içindeki izin kontrolü, SMS segment bilgisi, worker kapanışı ve Claude Code ayarları
kodları ve testleriyle eşleştirildi. Bu tur uygulama kodunda yeni bir düzeltme gerektiren bulgu çıkmadı.
Takvim/uzatma kabulü teknik test sonucu olarak değerlendirilmez.

- İzole `make check`: **385 PHPUnit / 6.148 assertion, 160 Vitest**, lint ve statik analiz temiz; 82,74 sn.
  `make test` bu hedefin içinde çalıştı. Bağımlılıklar aynı lock dosyalarıyla kurulmuş test kopyasından kullanıldı.
- İzole tam Playwright paketi: **38 geçti, 1 ücretli test atlandı**, 522,56 sn. Kural ve onay değişiklikleri,
  iki düzeltmede toparlanma ve sınırda durma, altıdan fazla 429, Unicode/emoji, iki sekme, eski yanıt,
  sayfadan ayrılma, A/B, iki dil, zamanlama ve ağ hataları kapsandı. Ekran görüntüleri de incelendi.
- Aynı günkü temiz kurulum, hook ve yük deneyleriyle kaynak dosyalarının özetleri birebir eşleşti.
  Temiz kurulumda paket indirmeleri ilk denemede ağ zaman aşımına uğradı; kaynak değişikliği veya elle
  migration/seed olmadan aynı `docker compose up` komutunun ikinci çalıştırması geçti.
  Demo akışı **413/413** mesaj gönderdi; tekrar seed mevcut veriyi korudu. Veritabanı kapalı health
  **3,029 sn / 503**, açılınca **0,063 sn / 200** döndü.
- Aynı kaynakla gerçek Docker hook'u cache dizinleri yokken ve ikinci koşuda geçti (**67,26 / 61,68 sn**).
  Gerçek Claude Code 2.1.337, ağsız yerel API fixture'ıyla **13/13** izin ve hook tetikleme kontrolünü geçti:
  kök/alt dizin `.env` okuma-yazma engeli, örnek dosyaya erişim ve izinli Edit/Write sonrası hook çalışması.
- Aynı kaynakla yük/arıza deneyi: **12 worker, 4.688 mesaj, 15/15 kontrol**. Sonuç **4.633 sent,
  21 failed, 25 skipped, 9 unknown**; provider'daki 4.642 tekil kabul, sent + unknown ile tutarlı.
  Çift kabul yok; izin iptal edilen 25 kişiye SMS gitmedi. En yüksek hız SMS **83**, e-posta **94** çağrı/sn.
  Doğrudan gönderime gelen 237 adet 429 ayrı sayıldı; sayılan denemeler altıyı aşmadı.
- Ücretsiz prova ardından gerçek Claude'da önceden seçilen dört senaryo birer kez çalıştırıldı:
  **L01** tarayıcıda A/B + TR/EN üretim, B/EN SMS düzenleme, ikinci onay ve 11 doğru tekil teslim;
  **L01-r** kitle ve içerikte iki ortak otomatik düzeltme;
  **L04** desteklenmeyen yaş; **L06** belirsiz VIP. Dördünün model ve backend kontrolleri geçti.
  L01-r'de iki bozuk yanıt yerel fixture'dan, bunların düzeltmeleri gerçek API'den geldi.
- Canlı üretimdeki **24 alan** dil ve yazım açısından tek tek incelendi; tamamı geçti. İnceleme öncesi çıkış 6
  (inceleme gerekli), çevrimdışı inceleme tamamlanınca 0 oldu; ham kayıtlar ve metinler değiştirilmedi.
- **6 ücretli çağrı**, hepsi tek deneme ve tam kullanım kaydı: **11.116 girdi + 2.230 çıktı token'ı**,
  liste fiyatıyla yaklaşık **0,044532 $**. Bütçe **0,81 $** idi; her koşunun olası düzeltmeleri de başlamadan
  ayrıldı. Defter iki yerel fixture'ı da saydığı için korumacı toplam **0,044792 $** gösterir. Console faturası
  veya kalan bakiye okunmuş değildir. Başarılı sonuç aramak için koşular tekrarlanmadı.
- README, CLAUDE, DECISIONS, REQUIREMENTS, ACCEPTANCE, PLAN ve oturum dizini yeniden karşılaştırıldı.
  README'deki birikmiş eski test özetleri tek güncel tabloya indirildi; açık bırakılmış karar gerekçesi yok.
  Tarihsel oturum metinleri korunarak 19 dosya sır ve kişisel yol açısından tekrar tarandı; aday kaynaklarda
  gerçek anahtar bulunmadı ve `.env` Git dışında. Göreli belge bağlantıları ve başlık çapaları sağlam.

Bu kayıt, teknik ve canlı model örneklerinin sonucudur; her olası model çıktısının kusursuzluğu anlamına gelmez.
Önizleme ve insan onayı ürünün parçası olarak kalır. CI, teslim commit'inde temiz klondan iki hedefi tekrar
çalıştırır; güncel durum README'deki Actions bağlantısından izlenir.
