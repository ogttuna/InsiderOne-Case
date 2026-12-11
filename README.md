# Smart Campaign Composer

Pazarlamacının doğal dilde yazdığı kampanya brief'ini Claude ile **hedef kitle kuralına** ve **SMS / e-posta
taslaklarına** çeviren bir uygulama. Çıktılar backend'de doğrulanır ve insan onayına sunulur. Onaylanan mesajlar
kuyruk üzerinden mock provider'a gönderilir ve gönderim canlı izlenir. Claude önerir, son kararı insan verir.
Alıcılar sahte kişilerdir; hiçbir mesaj gerçek birine gitmez.

> **Durum:** Çekirdek akış, dört bonus ve 10 Aralık değerlendirme geri bildiriminin düzeltmeleri tamamlandı.
> Mock testler, tarayıcı akışları, gerçek Claude değerlendirmesi ve yük deneylerinin sonuçları
> [Test ve kalite](#test-ve-kalite) bölümündedir. Her push ve pull request temiz klonda
> [GitHub Actions](https://github.com/ogttuna/InsiderOne-Case/actions) ile kontrol edilir.
>
> Kurulum ve kullanım aşağıda; teknik kararlar [DECISIONS.md](DECISIONS.md)'de,
> geliştirme ve doğrulama geçmişi [docs/PLAN.md](docs/PLAN.md)'de tutulur.
> Bilinen sınırlar [Durum](#durum) bölümünde açıkça belirtilir.

## Belgeler

| Belge                                          | İçerik                                                                                |
| ---------------------------------------------- | ------------------------------------------------------------------------------------- |
| [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md)   | Şartname maddeleri (`R-xx`), bonuslar (`B-x`), belirsizlikler ve teknoloji seçimleri   |
| [docs/PLAN.md](docs/PLAN.md)                   | Sıralı geliştirme aşamaları, kapsamları ve tamamlanma kanıtları (komut, tarih, sonuç) |
| [docs/ACCEPTANCE.md](docs/ACCEPTANCE.md)       | Kullanıcı akışları ve hata senaryoları için beklenen davranışlar ve doğrulama durumu  |
| [DECISIONS.md](DECISIONS.md)                   | Verilmiş kararlar ve gerekçeleri                                                      |
| [ai-sessions/](ai-sessions/README.md)          | Claude oturum export'ları                                                             |

## Hızlı başlangıç

Gereksinim: Docker Engine 25+ ve Docker Compose v2. Makinede PHP ya da Node kurulu olması gerekmez.

```bash
git clone https://github.com/ogttuna/InsiderOne-Case.git && cd InsiderOne-Case
docker compose up       # ya da arka planda: make up
```

Uygulama <http://localhost:8000> adresinde açılır. Yalnızca bu makineden erişilebilir (port `127.0.0.1`'e bağlı).
API, başka sitelerden gelen yazma isteklerini reddeder ([DECISIONS.md](DECISIONS.md) §16). Gerçek Claude için
aşağıdaki [Claude: mock ve gerçek mod](#claude-mock-ve-gerçek-mod) bölümüne bakın; varsayılan mod sahte servistir ve
anahtar gerektirmez.

### Build

Ayrı bir build adımı yoktur. `docker compose up` sırasıyla şunları yapar:

- PHP imajını derler; konteyner açılırken Composer bağımlılıklarını kurar.
- `assets` servisi `npm ci` ve `vite build` çalıştırıp çıkar; Laravel `public/build` dizinini sunar.
- `.env` yoksa `.env.example`'dan oluşturur ve `APP_KEY` üretir.
- Veritabanı migration'larını ve demo verisini (seed) çalıştırır.
- Uygulamayı, kuyruk worker'larını, mock provider'ı ve sahte Claude servisini başlatır.

İlk açılış internet ister: Docker imajları, Composer ve npm paketleri indirilir. Yazı tipi repodadır, build sırasında
indirilmez. Temiz bir kopyada, PHP imajı derlendikten sonra yığın elle bir adım olmadan 81 sn'de sağlıklı oldu
([docs/PLAN.md](docs/PLAN.md) Aşama 18).

Kod değiştikten sonra:

- Ön yüz: `docker compose run --rm --no-deps assets` yeniden derler. `make vite` HMR'lı geliştirme sunucusu açar.
- Kuyruk işleri, gönderim kodu, mock provider ya da sahte Claude: `make restart`. Bu servisler kodu kendiliğinden
  yeniden yüklemez.

### Örnek akış

1. **Yeni kampanya** ekranında örnek brief'lerden "İstanbul, %30 indirim"i seçip **Üret**'e basın. Bu, şartnamenin
   örneğidir.
2. Önce kitle görünür: kural, eşleşen ve ulaşılabilir kişi sayısı. Sonra SMS ve e-posta taslakları ekrana akar.
   Taslak tamamlanınca kampanya olarak kaydedilir ve kampanya ekranı açılır.
3. Kampanya ekranında şehir, gün ve alışveriş koşullarını, ardından metinleri düzenleyin. Kitle sayıları ve
   kişiselleştirilmiş önizleme yeni kurala göre hesaplanır. **Kaydet**, kuralı ve bütün metinleri birlikte yeni
   revizyona yazar. Kitle değiştiyse farkı inceleyip güncel kitleyi onaylayın.
4. **Onayla ve gönder** bir özet penceresi açar: revizyonu, farklı kişi sayısını, SMS/e-posta sayılarını ve varsa
   planlanan zamanı kontrol edin. Yalnız penceredeki ikinci onay gönderimi başlatır veya planlar. Vazgeçmek
   hiçbir gönderim oluşturmaz.
5. Gönderim panosu (`/campaigns/{id}/delivery`) durumu canlı gösterir. Demo provider'ı arada hata, gecikme ve 429
   döndürdüğü için panoda yeniden denenecek mesajlar ve nedenleri görünür; örnek kampanya denemede 13 sn'de bitti.
   **Sistem durumu** (`/system`) bütün kampanyaların metriklerini ve sağlık kontrolünü gösterir.

Sol menüde üç ekran vardır: yeni kampanya, kampanyalar (`/campaigns`) ve sistem durumu.

> Linux'ta konteynerler varsayılan olarak UID/GID `1000` ile çalışır. Kullanıcınızın UID'i farklıysa `make up`
> kullanın (UID'inizi kendisi geçirir) ya da `HOST_UID` / `HOST_GID` ortam değişkenlerini export edin.

## Şartname nasıl karşılandı

Maddelerin tam listesi ve izlenebilirliği [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md)'de. Gerekçeler
[DECISIONS.md](DECISIONS.md)'de; § numaraları oraya aittir.

| Şart | Nasıl | Ayrıntı |
| ---- | ----- | ------- |
| Segment kuralı backend'de doğrulanır, SQL olarak çalıştırılmaz | Claude kuralı JSON olarak yazar. `SegmentRule::fromArray` her alanı doğrular; bilinmeyen anahtar dahil geçersiz ya da desteklenmeyen bir parça bütün kuralı reddeder. Koşullar parametreli `EXISTS` alt sorgularıdır. Desteklenmeyen bir istek (ör. yaş) sessizce değiştirilmez; neyin desteklenmediği hata olarak döner | §13, §14 |
| İzni olmayan kişiye o kanaldan mesaj gitmez | İzin ve adres sayımda, onayda ve her gönderimin claim UPDATE'inde kontrol edilir. Claim, mesaj ve alıcıyı kısa süre kilitler; HTTP kilit dışında yapılır. Claim'den önce iptal edilen izin gönderimi engeller; önceki sonuç belirsizse `unknown`, değilse `skipped` olur. Claim sonrasındaki iptal başlamış çağrıyı geri alamaz | §13, §17 |
| SMS ≤ 160, e-posta konusu ≤ 80 karakter | Karakterler Unicode'a göre sayılır (NFC ve grafem; backend'de `TextLength`, ekranda `textLength.ts`, ortak örneklerle test edilir). Sınır, her ulaşılabilir kişinin değerleri yerleştikten sonra kontrol edilir. Model taslağı, düzenleme, önizleme ve onay aynı denetleyiciyi (`DraftChecker`) kullanır. Ayrıca şablonda ve kişiselleştirilmiş önizlemede GSM-7 / UCS-2 kodlaması ile tahmini SMS parça sayısı gösterilir; dil kitlesinde en yüksek parça ve çok parçalı alıcı sayısı hesaplanır. Bu bilgi 160 sınırını veya provider'a gönderilen tek mesajı değiştirmez | §15, §16 |
| `{{first_name}}` gibi değişkenler | `{{first_name}}`, `{{last_name}}`, `{{city}}`. Bilinmeyen bir değişken reddedilir. Boş bir değer raporlanır; yerine yedek metin konmaz | §15 |
| Asenkron kuyruk, kanal başına saniyede en çok 100 mesaj | PostgreSQL üzerinde Laravel database kuyruğu, 4 worker. Kanal başına hız sınırlayıcı (`ChannelRateLimiter`) her çağrıya bir slot verir; ayar 1–100 arasıdır, dışındaki bir değerde uygulama açılmaz. Son yük deneyinde ölçülen tepe: SMS'te 83, e-postada 94 çağrı/sn | §19 |
| Aynı mesaj aynı kişiye iki kez gitmez | Onayda kişi ve kanal başına bir `messages` satırı ve iş, aynı transaction'da yazılır. Her mesajın bir idempotency anahtarı vardır; provider bir anahtarı bir kez kabul eder. Bir mesaja aynı anda tek çağrı yapılır (deneme numarasıyla koşullu güncelleme). Kuyruk işi birden fazla çalışabilir; ikinci gönderim olmaz | §17, §18 |
| Retry stratejisi (adaya bırakılmış) | 5xx ve 408: üstel bekleme 1, 2, 4, 8, 16 sn (en çok 30, rastgele payla), en çok 6 sayılan gönderim denemesi. Doğrudan gönderime gelen ve kaydedilen 429 ayrı sayılır; bu hakkı tüketmez ve hata beklemesini artırmaz. `Retry-After` kısaltılmadan bütün kanal bekler; 60 dakikalık süre sınırı korunur. Diğer 4xx: kalıcı hata. Yanıt yoksa mesaj anahtarla sorgulanır; sorgunun 429'u önceki yanıtsız gönderimi deneme hesabından çıkarmaz. Sonucu öğrenilemeyen mesaj `failed` değil `unknown` gösterilir. Çöken worker'ın işi 30 sn sonra başka worker'a geçer | §18 |
| Canlı durum, metrics, health check | Gönderim panosu 1,5 sn'de bir sorar ve gönderim bitince durur. `GET /api/metrics`, `GET /api/health` (hazır olma), `/up` (canlılık). Biten kampanyalar provider'ın kayıtlarıyla karşılaştırılır | §21 |
| Claude çıktısı yapılandırılmış JSON, backend'de kontrol | İki çağrı: önce kitle kuralı, kural kullanılabilirse içerik. İkisi de JSON şemasıyla istenir ve yine sıkı ayrıştırılır. Başarısız üretim hiçbir şey kaydetmez; ekran hatanın türünü gösterir | §15, §20 |
| Testler gerçek API anahtarı olmadan, mock LLM ile | Testler SDK'nın HTTP katmanını taklit eder; `phpunit.xml` anahtarı boşaltır, ağa çıkılmaz. Uygulamanın varsayılanı da yerel sahte Claude servisidir | §15, §20 |
| Birkaç bin sahte kullanıcı | 3.330 alıcı ve alışveriş geçmişleri (sepete ekleme, satın alma), kanal izinleri, şehir ve dil | §12, §26 |
| Hata, gecikme ve 429 döndüren mock provider | Ayrı HTTP servisi. Demoda varsayılan olarak çağrıların %5'i 503, %2'si 429, %1'i yavaş yanıt alır; yeniden denemeler panoda görünür ([Mock provider](#mock-provider)) | §17 |
| `docker compose up`, `make test`, README, DECISIONS, `ai-sessions/`, `.env.example` | Hepsi repoda. Anahtar `.env`'deki `ANTHROPIC_API_KEY`'den okunur | §1, §20 |

## Bonuslar

Dört bonusun dördü de yapıldı.

| Bonus | Ne yapar | Nasıl denenir |
| ----- | -------- | ------------- |
| Zamanlanmış gönderim (B-1) | Onayda gönderim 1 dakika ile 30 gün arasında ileri bir saate planlanır. Saat tarayıcının saat dilimiyle seçilir; sunucuya UTC gider. Saati gelmeden iptal edilebilir (§24) | Kampanya ekranında **İleri bir zamana planla**; iptal gönderim panosunda |
| A/B varyantları (B-2) | Claude tek çağrıda iki içerik varyantı yazar. İkisi düzenlenir, önizlenir ve birlikte onaylanır. Kitle kişi bazında yarıya bölünür; herkes iki kanalda da aynı varyantı alır. Sonuçlar varyant bazında gösterilir (§25) | Üretimde **A/B testi** kutusu |
| Kullanıcının dili (B-3) | Claude her metni Türkçe ve İngilizce yazar. Her alıcı kayıtlı diline göre birini alır; dili boş ya da desteklenmiyorsa Türkçe (§26) | Demo verisinde 300 İngilizce alıcı var. Önizlemede kişi seçince alacağı dil ve nedeni görünür; düzenleyicide dil sekmeleri |
| CI (B-4) | Her push ve pull request'te GitHub Actions'ta iki paralel iş: `make check` ve `make e2e`. Temiz klonda, secret olmadan çalışır (§23) | [Actions](https://github.com/ogttuna/InsiderOne-Case/actions) |

## Claude: mock ve gerçek mod

Uygulama Claude'a resmî PHP SDK'sı ([`anthropic-ai/sdk`](https://github.com/anthropics/anthropic-sdk-php) 1.15) ile
bağlanır. Hangi modelle üretileceğini `.env`'deki `ANTHROPIC_MODE` belirler ([DECISIONS.md](DECISIONS.md) §20):

- `fake` (varsayılan): yığındaki sahte Claude servisi (`fake-anthropic`). Anahtar gerekmez, ücret yoktur.
- `real`: Claude API. Model `ANTHROPIC_MODEL` ile seçilir; varsayılan `claude-sonnet-5-5`.

Gerçek Claude ile çalıştırmak için `.env`'de şunları ayarlayıp `make restart` çalıştırın:

```bash
ANTHROPIC_MODE=real
ANTHROPIC_API_KEY=...   # Claude Console'dan alınan anahtar
```

- **Ekranda mod:** Üretim ekranı hangi modda olunduğunu gösterir.
- **Hata:** Gerçek modda anahtar yoksa ya da hatalıysa, Claude 429 ya da başka bir hata verirse anlaşılır bir hata
  görünür. Uygulama hiçbir zaman sessizce sahte servise dönmez.
- **Anahtar:** Yalnızca backend'de okunur. Sayfaya, ön yüz paketine ve loglara girmez.
- **Çağrı ve süre sınırları:** Önce kitle kuralı, sonra akışlı içerik istenir. Tamamlanmış yanıt JSON, kural veya
  içerik doğrulamasından geçmezse hata bilgileri modele geri gönderilir. Kitle ve içerik **toplam en fazla iki
  düzeltme hakkını paylaşır**: normalde iki, düzeltmelerle en fazla dört model çağrısı. Her çağrının bağlantı/hata
  tekrarı ayrıca ilk deneme dahil en fazla ikidir; dolayısıyla en fazla sekiz HTTP denemesi olabilir. Bir çağrının
  bağlanıp cevaba başlaması için 60 sn, başlayan içerik akışının bitmesi için 180 sn vardır (sessiz okumada en çok
  30 sn taşma). Bu süreler çağrı başınadır; düzeltmeler toplam üretim süresini uzatabilir.
- **Düzeltme davranışı:** Ekran düzeltme sayısını gösterir ve eski geçersiz metinleri temizler. İki düzeltme de
  yetmezse açık hata gösterilir, kampanya kaydedilmez. Belirsiz/desteklenmeyen brief, ret, yarım akış, token sınırı
  ve bağlantı hatası için içerik düzeltmesi başlatılmaz. Kullanıcı brief'i değiştirebilir veya yeniden üretebilir.
- **Kayıt ve bütçe:** Her model çağrısı token sayıları ve `repair` (0, 1 veya 2) ile bir log satırı yazar.
  Canlı değerlendirme betiği iki olası düzeltmenin maliyetini de başlamadan ayırır. Eksik kullanım veya çağrı
  kaydında ayrılan tutarın tamamı sayılır ve sonraki koşu başlatılmaz.
- **Ücret:** Testler ve `make e2e` her zaman sahte servisle çalışır, ücret çıkmaz. Canlı değerlendirme
  ([Deneyler](#deneyler)) ve gerçek mod açıkken arayüzden yapılan üretimler ücretli API çağrısı yapar.

### Sahte Claude servisi

Uygulama sahte servise de SDK üzerinden, gerçek API'ye bağlanır gibi bağlanır. Servis (`docker/fake-anthropic`,
bağımlılıksız Node) Messages API'nin biçiminde ve akışla cevap verir. Aşağıdakiler örnektir; aynı cümlenin birebir
yazılması gerekmez. Küçük bir kalıp sözlüğü şehir, `son N gün`, sepete ürün ekleme ve alışveriş yapma/yapmama
bilgilerini okur. Örneğin:

> Lütfen Ankara’daki son 15 günde sepetine ürün ekleyip satın almamış müşterilere %17 indirim ve SEPET17 kodunu hatırlat. Samimi ve kısa olsun.

- Şehir backend'in verdiği mevcut şehirlerden biri olmalı. Bütün etkinlikler aynı 1–365 günlük pencereyi kullanır;
  koşullar birlikte sağlanır. Türkçe/ASCII harf, apostrof ve boşluk farkları tolere edilir.
- `%1`–`%100` tam sayı indirim, `SEPET17 koduyla` gibi açık bir kod, `ücretsiz kargo`, `teşekkür` ve
  `sepet hatırlatması` / `hatırlat` metne yansır. Kodun yazımı korunur. TR/EN ve A/B aynı tekliften üretilir; brief'te olmayan
  indirim, son tarih, URL veya teslimat sözü eklenmez.
- Bu bir doğal dil modeli değildir. Tanınmayan kelimeler/koşullar, OR, yaş, olay sırası veya farklı gün
  pencereleri `needs_changes` döndürür; bilinen koşullar seçilip diğerleri atlanmaz. Eksik gün/teklif veya
  tanımsız VIP/sadakat için neyin açıklanması gerektiği gösterilir. Böyle bir yanıtta içerik çağrısı yapılmaz.

| Brief                                                                                                                                 | Sonuç                          |
| ------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------ |
| Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun. | İstanbul, 30 gün (şartnamenin örneği) |
| Son 14 günde sepetine ürün ekleyip alışveriş yapmayan Ankara'daki kullanıcılara ücretsiz kargo hatırlatması gönder.                    | Ankara, 14 gün                 |
| Son 7 günde alışveriş yapan kullanıcılara teşekkür mesajı gönder.                                                                     | Son 7 günde alışveriş yapanlar |
| İstanbul'da yaşayan 30 yaş üstü kullanıcılara yeni sezon indirimini duyur.                                                            | Desteklenmeyen istek (yaş)     |
| Sadık müşterilere bir şeyler gönder.                                                                                                  | Belirsiz kitle ve teklif       |

Hata durumlarını elle denemek için, tanınan bir brief'in sonuna şu işaretlerden biri eklenebilir:

| İşaret | Etkisi |
| ------ | ------ |
| `#invalid-rule` | Geçersiz kural; içerik çağrısı yapılmaz |
| `#repair-rule` | İlk kural geçersizdir; doğrulama hatası geri gönderilince doğru kural gelir |
| `#repair-draft` | İlk içerik geçersizdir; düzeltmede eski metinler temizlenir ve geçerli içerik akar (A/B ve iki dil dahil) |
| `#invalid-draft` | Şemaya uymayan taslak |
| `#unknown-variable` | Taslakta bilinmeyen bir değişken (`{{discount_code}}`) |
| `#too-long` | Değerler yerleşince 160'ı aşan SMS |
| `#max-tokens` | Model uzunluk sınırına takılır |
| `#drop` | Bağlantı yanıtın ortasında kopar |
| `#slow-audience` | Kitle yanıtı 3 sn gecikir |

Sahte servis yaptığı çağrıları ve nasıl bittiklerini `GET /calls` ile listeler (e2e testleri için).
Kalıp ve taslak testleri `docker/fake-anthropic/answers.test.mjs` ile `make test` kapsamındadır.
`tests/e2e/mock-brief.spec.ts`, değiştirilmiş brief'in kuralını, kişi/kanal sonucunu, iki dilde A/B metinlerini ve
provider'a ulaşan teklifi; ayrıca reddedilen koşulu, yarım akışı ve bağımsız eşzamanlı istekleri kontrol eder.

## Mock provider

SMS ve e-posta sağlayıcısını taklit eden ayrı bir HTTP servisidir (`docker/mock-provider`, bağımlılıksız Node 24,
kalıcı SQLite kaydı). Uygulama onunla yalnızca HTTP üzerinden, gerçek bir sağlayıcıyla konuşur gibi konuşur
([DECISIONS.md](DECISIONS.md) §17).

- **Gönderim:** Kanal başına endpoint vardır: `POST /v1/sms`, `POST /v1/email`. Her istek bir `Idempotency-Key`
  taşır. Aynı anahtar ikinci kez gelirse ilk kabul döner. Anahtarla durum sorgusu: `GET /v1/{kanal}/{anahtar}`.
- **Kendi hız sınırı:** Bir kanalda 1 saniyede 100'den fazla çağrı gelirse fazlasına 429 döner.
- **Hata türleri:** Her biri 0 ile 1 arasında bir olasılıktır:
  - `PROVIDER_RATE_LIMITED_RATE`: 429, `Retry-After` ile;
  - `PROVIDER_FAIL_RATE`: 503;
  - `PROVIDER_SLOW_RATE`: yavaş yanıt;
  - `PROVIDER_LOSE_RATE`: mesajı kabul eder ama yanıtı kaybeder;
  - `PROVIDER_REJECT_RATE`: 422, kalıcı ret.
- **Demo varsayılanları:** `docker compose up` ile çağrıların %5'i 503, %2'si 429 (`Retry-After` 1 sn), %1'i yavaş
  yanıt (5 sn) alır. Yanıt kaybı ve kalıcı ret kapalıdır. Böylece demoda yeniden deneme, 429 ve zaman aşımı görünür.
  İzole yığında demo verisinin tamamıyla denendi; örnek kampanyanın 417 mesajı:
  - hatasız ayarlarla 3 sn'de, bu varsayılanlarla 13 sn'de bitti;
  - ikisinde de hepsi gönderildi, çift gönderim olmadı;
  - demo ayarlarıyla 33 mesaj yeniden denendi; 503, 429 ve yanıtsız çağrılar panoda ve sistem sayfasında görünür.

  e2e testleri ve CI hatasız çalışır (`compose.e2e.yaml`). Yük deneyi kendi ayarlarını verir, örneğin %15 hata ve
  %5 yanıt kaybı.
- **Değiştirmek:** İki yol vardır:
  - başlatırken kabuk ortam değişkeniyle, örneğin hepsini kapatmak için
    `PROVIDER_FAIL_RATE=0 PROVIDER_RATE_LIMITED_RATE=0 PROVIDER_SLOW_RATE=0 make up`;
  - çalışırken `PUT http://localhost:8090/_control` ile, örneğin `{"fail_rate": 0}`.

  Oranları `.env`'e yazmayın: compose `.env`'i e2e yığınında da okur.
- **Görüntüleme:** Provider'ın kabul ettiği mesajlar <http://localhost:8090/v1/messages> adresinde
  (`?campaign_id=` ile süzülür). Çağrı istatistikleri, kanal başına herhangi bir saniyede gelen en çok çağrı dahil,
  <http://localhost:8090/_stats> adresinde.

## Demo verisi ve referans tarihi

- **Alıcılar:** İlk açılışta 3.330 sahte alıcı ve alışveriş geçmişleri (sepete ekleme ve satın alma) yüklenir.
  3.000'i Türkçe, 300'ü İngilizce (`en`, `en-GB`, `en-US`, `EN`). 30 kişinin dili boş ya da desteklenmiyor (boş,
  `de`, `fr-FR`, `es`); bunlara Türkçe gider. Telefonlar `+999` ile başlar, e-postalar `example.com` alan adındadır;
  hepsi mock veridir.
- **Referans tarihi:** İlk kurulumda o günün tarihi demo referans tarihi olarak saklanır. Örnek olaylar bu tarihten
  önceki 90 güne yayılır. "Son 30 gün" gibi kitle pencereleri de bu tarihe göre hesaplanır. Böylece uygulama haftalar
  sonra açılsa da aynı kitleyi bulur.
- **Gerçek saat:** Kuyruk, retry, hız sınırı ve kayıt zamanları referans tarihini değil, gerçek saati kullanır.
- **Seed'in davranışı:** Seed her açılışta çalışır ama yalnızca eksik alıcıları ekler. Var olan bir kişiyi, iznini ya
  da olayını değiştirmez; demo sırasında kapatılan bir izin kapalı kalır.
- **Sıfırlama:** Veriyi ve referans tarihini sıfırdan üretmek için `make destroy && make up` (veritabanı silinir).

Ayrıntılar [DECISIONS.md](DECISIONS.md) §12'de.

## Komutlar

| Komut          | Açıklama                                                              |
| -------------- | --------------------------------------------------------------------- |
| `make up`      | Yığını derleyip arka planda başlatır ve sağlıklı olmasını bekler      |
| `make down`    | Yığını durdurur (`make destroy` veritabanı volume'unu da siler)       |
| `make test`    | PHPUnit (ayrı PostgreSQL test veritabanında) ve Vitest testleri       |
| `make e2e`     | Playwright akışı; ayrı ve geçici bir yığında, yalnızca referans veri setiyle |
| `make lint`    | Pint, ESLint ve Prettier kontrolü (`make format` düzeltir)            |
| `make analyse` | Larastan (level 8) ve `vue-tsc` tip kontrolü                          |
| `make check`   | Tüm kalite kapıları: lint, analyse ve test                            |
| `make vite`    | Static build yerine HMR'lı Vite dev server (<http://localhost:5173>)  |
| `make restart` | Web sunucusunu, queue worker'larını, mock provider'ı ve sahte Claude servisini yeniden başlatır |
| `make shell`   | `app` konteynerinde shell açar                                        |

## Mimari özeti

Tek bir Laravel uygulaması hem JSON API'yi hem de Vue SPA'yı aynı origin'den sunar. Kuyruk worker'ları aynı kodla
ayrı süreçlerde çalışır. Mock provider ve sahte Claude uygulamanın dışında, ayrı HTTP servisleridir. Mimari kararlar
[DECISIONS.md](DECISIONS.md) §1'de.

```
brief ─► Claude: segment kuralı (JSON) ─► backend doğrulaması ─► kitle sayıları
      ─► Claude: SMS / e-posta taslakları (JSON, stream) ─► backend doğrulaması
      ─► kampanya olarak kayıt (revizyon 1) ─► önizleme / düzenleme (yeni revizyonlar)
      ─► insan onayı (incelenen revizyon ve kitle; onaylanan kitle saklanır)
      ─► kuyruk ─► mock provider ─► canlı takip (dashboard polling)
```

Teknoloji: PHP 8.4 ve Laravel 13; Vue 3, TypeScript, Vue Router ve Vite; PostgreSQL 18. Kuyruk, PostgreSQL üzerinde
Laravel'in database kuyruğudur; ayrı bir Redis ya da broker yoktur.

Servisler:

| Servis          | Rol                                                                                                   |
| --------------- | ----------------------------------------------------------------------------------------------------- |
| `app`           | Laravel 13 / PHP 8.4. `/api/*` altındaki JSON API'yi ve Vue SPA'yı **aynı origin'den** sunar          |
| `queue`         | Aynı kod ve imajla çalışan database queue worker'ları (varsayılan 4 kopya, `QUEUE_WORKERS`)           |
| `fake-anthropic` | Sahte Claude servisi (mock LLM). Gerçek Messages API'nin biçiminde yanıt verir; SDK üzerinden çağrılır |
| `mock-provider` | SMS / e-posta sağlayıcısını taklit eden ayrı HTTP servisi (Node, kalıcı SQLite kaydı); port 8090      |
| `db`            | PostgreSQL 18. Uygulama verisi, kuyruk tabloları ve ayrı test veritabanı (`campaign_composer_test`)   |
| `assets`        | Tek seferlik iş: `npm ci` ve `vite build` çalıştırıp çıkar. Laravel `public/build` dizinini sunar     |
| `vite`          | Yalnızca `make vite` ile açılır. HMR'lı geliştirme sunucusu                                           |

Worker kapanışı: `queue` için `stop_grace_period: 30s` tanımlıdır. Normal Compose durdurmasında worker
mevcut işi bitirir ve yeni iş almadan çıkar; işin süre sınırı 20 sn, kuyruğun yeniden alınma süresi 30 sn'dir.
Bu ayarı mevcut konteynerlere geçirmek için `docker compose up -d --no-deps queue` gerekir; yalnız
`restart` konteyner ayarını yenilemez. Zorla kapatmada aynı mesajın sabit gönderim anahtarıyla toparlanması
devam eder. Normal `local` ortamında web ve worker'ların 0 koduyla kapandığı doğrulandı. Önceki web
137 sonucu `testing` ortamında Laravel'in sinyal işleyicilerini kapatmasından kaynaklanıyordu; normal
çalışma modunun sonucu değildi. Uzun HTTP/LLM akışlarının kapanışta tamamlanma garantisi yoktur.
Ayrıntı: [DECISIONS.md](DECISIONS.md) §17.

Kodda sorumluluklar:

| Yer | Sorumluluk |
| --- | ---------- |
| `app/Generation/` | Claude'la konuşan tek sınıf `Claude`. Cevapların ayrıştırılması: `ModelJson`, `SegmentAnswer`, `Draft`. Metin kontrolü: `DraftChecker`, `MessageTemplate` |
| `app/Audience/` | Kural, sayım ve kitle sürümü: `SegmentRule`, `AudienceCounter`, `AudienceState` |
| `app/Campaigns/` | Kampanyanın tek değişme yolu `CampaignReview`: revizyon, onay, planlı gönderimin iptali |
| `app/Delivery/` | Gönderim. Mesajların yazılması: `DeliveryScheduler`. Durum geçişleri: `MessageSender`. Hız sınırı: `ChannelRateLimiter`. Provider'la konuşan tek sınıf: `ProviderClient`. A/B bölmesi: `VariantSplit` |
| `app/Monitoring/` | Metrics ve health (`DeliveryWatch`) |
| `app/Jobs/SendMessage.php` | Mesaj başına kuyruk işi |
| `resources/js/` | Vue SPA: sayfalar, bileşenler, saf mantık (`lib/`, Vitest ile test edilir) |

### API

| Endpoint                   | Ne yapar                                                                                                      |
| -------------------------- | ------------------------------------------------------------------------------------------------------------- |
| `POST /api/audience/count` | Kuralın eşleşen, ulaşılabilir, SMS ve e-posta sayılarını ve demo referans tarihini döndürür. Kural biçimi [DECISIONS.md](DECISIONS.md) §13'te. |
| `POST /api/generations`    | Brief'ten kitle ve taslak üretir; NDJSON akışı (`audience`, `delta`, gerekirse `repairing`, sonunda `done` ya da `error`). Tamamlanan taslak kampanya olarak kaydedilir. Metinler Türkçe ve İngilizcedir (`delta`'da `language`). `ab_test: true` ile Claude iki varyant (A ve B) yazar. Ayrıntı [DECISIONS.md](DECISIONS.md) §15–16, §25 ve §26'da. |
| `GET /api/campaigns`, `GET /api/campaigns/{id}` | Liste: kampanyalar, en yenisi önce, 20'şerlik sayfalarla (`?page=`, `?status=draft\|approved`). `meta`'da sayfa sayısı ve bütün kampanyalar için toplam, taslak ve onaylı sayıları var. Tek kampanya: son revizyon, kitle ve kitle sürümü, kontroller, onaylanabilirlik ve önizleme için örnek kişiler. İngilizce metinler `revision.en` ve `checks.en` altında; `audience.languages` dil başına kişi sayısını verir. A/B kampanyasında B varyantı (`revision.b`, `checks_b`) ve kitlenin varyantlara bölünmesi (`split`) da döner. `?audience_since=` incelenen sürümden bu yana kitlede ne değiştiğini döndürür |
| `POST /api/campaigns/{id}/revisions` | Kuralı (`rule`) ve metinleri birlikte yeni revizyon olarak kaydeder (`base_revision` ile; başkası arada kaydettiyse 409). İngilizce metinler `en` altında gönderilir. A/B kampanyasında B varyantı da `b` altında gönderilir |
| `POST /api/campaigns/{id}/preview` | `rule` ve `base_revision` ile kaydedilmemiş kuralın kitlesini, sayılarını ve örneklerini hesaplar; ekrandaki metni bu kitleyle kontrol eder ve seçilen kişinin değerleriyle, kişinin alacağı dilde doldurur; metin kaydetmez. Kişinin dilini (`language`: dil, kayıtlı dil, varsayılan mı) döndürür. A/B kampanyasında iki varyantı ve kişinin alacağı varyantı da döndürür |
| `POST /api/campaigns/{id}/approval` | Son kaydedilmiş revizyonu incelenen kitle için onaylar (`revision`, `audience_version`); kitle değiştiyse 409 ve fark. Aynı transaction'da mesajları ve kuyruk işlerini yazar. İsteğe bağlı `scheduled_for`: UTC farkı olan bir ISO 8601 zaman, 1 dakika – 30 gün ileri; gönderim o saatte başlar. Şartlar ve hata kodları [DECISIONS.md](DECISIONS.md) §16–17 ve §24'te |
| `POST /api/campaigns/{id}/schedule-cancellation` | Planlanan gönderimi saati gelmeden iptal eder; hiçbir mesaj gönderilmez. Gönderim başladıysa 409 `sending_started` ([DECISIONS.md](DECISIONS.md) §24) |
| `GET /api/campaigns/{id}/delivery` | Gönderimin canlı durumu: kanal ve durum bazında sayılar, provider çağrıları ve 429'lar, gönderilemeyenlerin nedenleri, bitince provider kayıtlarıyla karşılaştırma, sorunlular önce mesajlar. A/B kampanyasında varyant bazında sonuçlar (`variants`) ve mesaj başına varyant; mesaj başına dil (`language`) ([DECISIONS.md](DECISIONS.md) §17, §21, §25, §26) |
| `GET /api/metrics` | Bütün kampanyalar için gönderim metrikleri: kanal ve durum bazında mesajlar, denemeler, provider çağrıları (429, yanıtsız, …) ve çağrı hızı, kuyruk ve kuyrukta dönen işler, süresi geçmiş ve sonucu bilinmeyen mesajlar, provider karşılaştırması ([DECISIONS.md](DECISIONS.md) §21). Ekranda: `/system` |
| `GET /api/health` | Hazır olma: veritabanı (3 sn içinde yanıt vermezse 503 `unhealthy`), kuyruk ve gönderim uyarıları (`degraded`). Canlılık için `/up` |

### Dizin yapısı (özet)

```
app/                 Laravel uygulama kodu
resources/js/        Vue 3 + TypeScript SPA (giriş noktası: app.ts)
resources/views/     SPA'nın HTML kabuğu (app.blade.php)
routes/api.php       JSON API
routes/web.php       SPA catch-all rotası (/api ve /up hariç)
docker/              PHP imajı, entrypoint, PostgreSQL init script'leri, sahte Claude servisi ve mock provider
docs/                Gereksinimler, plan ve kabul kriterleri
tests/               PHPUnit testleri (Feature / Unit), ortak test örnekleri (Fixtures), tarayıcı kontrolü,
                     Playwright akışı (e2e) ve deneyler
ai-sessions/         Claude oturum export'ları
```

## Test ve kalite

**Son teslim kontrolleri (2026-12-11):** Testler geliştirme verisinden ayrı yığınlarda çalıştırıldı.

| Kontrol | Sonuç |
| ------- | ----- |
| `make check` | PHPUnit **385 test / 6.148 assertion**, Vitest **160 test** geçti. Pint, ESLint, Prettier, Larastan ve vue-tsc temiz |
| Tam mock Playwright paketi | **38 geçti, 1 ücretli test atlandı**. Atlanan gerçek Claude ekran akışı ayrıca aşağıdaki canlı denemede çalıştırıldı |
| Claude Code ayarları ve hook | Aynı kaynakta gerçek CLI ile **13/13** izin/tetikleme kontrolü; gerçek Docker ile cache dizinleri yokken ve ikinci çalıştırmada iki başarılı lint/test koşusu |
| Yük ve arıza deneyi | Aynı kaynakta **12 worker, 4.688 mesaj, 15/15 kontrol**. Worker çökmesi, yeniden başlatma, 429, yanıt kaybı ve izin iptali dahil. Çift kabul yok; provider'a ulaşan çağrılarda en yüksek SMS/e-posta hızı **83/94 çağrı/sn** |
| Gerçek Claude | **4/4 senaryo**, 6 ücretli çağrı. A/B + TR/EN, tarayıcıda düzenleme ve 11 mesajın doğru teslimi, iki otomatik düzeltme, desteklenmeyen yaş ve belirsiz VIP. 24 metin alanının dil incelemesi de geçti. Yaklaşık **0,044532 $**, 0,81 $ bütçe sınırının altında; bu bir fatura değil, token hesabıdır |
| CI | Her push ve pull request'te temiz klonda `make check` ve `make e2e`; güncel commit'in sonucu [Actions](https://github.com/ogttuna/InsiderOne-Case/actions) sayfasındadır |

Gerçek düzeltme deneyindeki iki hatalı yanıt kontrollü yerel fixture'dır; hata geri bildirimini alıp bunları
düzelten iki yanıt gerçek Claude'dan geldi. Model kalitesi ile backend güvenliği ayrı değerlendirildi.

Her aşamanın kanıtı (çalıştırılan komut, tarih ve sonuç) [docs/PLAN.md](docs/PLAN.md)'de. Senaryoların durumu
[docs/ACCEPTANCE.md](docs/ACCEPTANCE.md)'de.

- **CI** (`.github/workflows/ci.yml`): her push ve pull request'te GitHub Actions'ta iki paralel iş çalışır,
  `make check` ve `make e2e`. Yerel komutların aynısıdır, her şey Docker'dadır. Claude sahte servistir; API anahtarı
  ya da başka bir secret kullanılmaz. Başarısız bir koşunun Playwright izleri ve logları 7 gün saklanır
  ([DECISIONS.md](DECISIONS.md) §23).
- `make test`, ayrı bir PostgreSQL test veritabanında (`campaign_composer_test`) ve geliştirme veritabanına
  bağlanamayan bir test rolüyle çalışır. Laravel başka bir veritabanına bağlanmışsa (örneğin kalmış bir config
  cache'iyle) testler hiçbir şey yazmadan durur. Ağa çıkmaz: Claude yerine SDK'nın HTTP katmanında hazır yanıtlar
  kullanılır. Frontend testleri Vitest ile aynı komutta çalışır.
- Eşzamanlılık testi (`CampaignConcurrencyTest`): iki ayrı süreç aynı kampanyayı aynı anda onaylar ya da kaydeder;
  yalnızca biri geçmelidir.
- Kitle değişikliği testi (`CampaignAudienceTest`): sayılar aynı kalırken kişiler değişse de, izin, adres ya da ad
  değişse de onay reddedilir; güncel kitle incelenince onay geçer.
- Gönderim testleri (`DeliveryTest`, `DeliveryConcurrencyTest`, `DeliveryRateTest`, `ChannelRateLimiterTest`,
  `ChannelRateLimiterRaceTest`): provider HTTP katmanında taklit edilir, işler Laravel'in gerçek worker'ıyla
  çalışır. Kapsam [DECISIONS.md](DECISIONS.md)
  §17–19 ve [docs/PLAN.md](docs/PLAN.md) Aşama 8, 10, 11'de.
- Zamanlanmış gönderim testleri (`ScheduledDeliveryTest`, `ScheduleCancellationRaceTest`). Saat testin
  kontrolündedir. Sınananlar:
  - saatinden önce çağrı yapılmaz;
  - süre planlanan saatte başlar;
  - iptal ya hepsine işler ya hiçbirine.

  İptal ile o saatte çalışan worker iki ayrı süreçte yarıştırılır ([DECISIONS.md](DECISIONS.md) §24).
- A/B testleri (`AbVariantTest`):
  - iki varyantın üretimi, düzenlenmesi, kontrolü ve onayı;
  - demo verisinde her kişinin tek bir varyant alması ve bölmenin dengeli olması;
  - yeniden denemede varyantın değişmemesi;
  - planlı A/B kampanyasının iptali ([DECISIONS.md](DECISIONS.md) §25).
- Dil testleri (`tests/Unit/LanguageTest.php`, `tests/Feature/LanguageTest.php`):
  - `locale`'in dile çevrilmesi;
  - dilin kitle sürümüne girmesi (eski sürümler değişmeden);
  - her dilin kendi alıcılarıyla kontrolü;
  - her kişiye kendi dilinde gönderim;
  - onaydan sonra değişen dilin mesajı değiştirmemesi;
  - A/B ve planlı gönderimde dil ([DECISIONS.md](DECISIONS.md) §26).
- `node tests/Browser/generation-check.mjs`: üretim akışının tarayıcı kontrolü. `make up` açıkken çalışır; makinede
  Node 24 ve Google Chrome gerekir. **Geliştirme verisine yazar** (kampanya oluşturur). Kullanıcı testlerin
  geliştirme verisine dokunmamasını istediği için çalıştırılmıyor; ana akış `make e2e` ile ayrı veride sınanıyor.
- `make e2e`: 38 ücretsiz Playwright testi (ek gerçek Claude ekran testi yalnızca deneme betiğiyle çalışır):
  - `delivery.spec.ts`: örnek brief, SMS'i düzenleme, onay, takip ekranı ve provider'a ulaşan 2 SMS ile 2 e-posta;
    cevabı kaybolan onay, gönderim sırasında yenileme ve kapanan sekme; 40 aile emojili konu ve 12.000 "ğ"li gövde.
  - `rule-edit.spec.ts`: kuralı değiştirip yeni kişiyi önizleme, revizyona kaydetme, kişi/kanal özetini ikinci kez
    onaylayıp doğru alıcılara gönderme; boş/geçersiz kural, eski önizleme, pencere açıkken değişen revizyon,
    klavye odağı, mobil onay ve kaydedilmemiş kuralla ayrılma.
  - `campaign.spec.ts`: yenileme, düzenleme, önizleme, geçersiz düzenleme; iki sekme ve çift tık; B varyantının
    İngilizce metninde kayıt çakışması (karşılaştırma açık sekmenin metnini gösterir); inceleme sonrası değişen kitle;
    başka origin'lerden onay ve düzenleme denemesi.
  - `approval-answer.spec.ts`: gövdesi yarım kalan 200; ilk onay sürerken dönen kontrol; kontrollerden sonra da
    belirsiz kalan onay; cevap gelmeden başka sayfaya geçen kullanıcı orada kalır, gönderim sürer.
  - `campaign-list.spec.ts`: 20'den fazla kampanyayla kampanyalar sayfası; sayfa sayfa her kampanyaya ulaşılması,
    bütün kampanyalardan sayılan filtre sayıları, yenileme ve geri düğmesinde sayfanın korunması. Bir kampanya
    API ile üretilir, gerisi izole veritabanında onun kopyalarıdır.
  - `language.spec.ts`: İngilizce (`en-GB`) ve desteklenmeyen dilli (`de`) iki alıcıyla üretim; önizlemede
    kişinin alacağı dil ve nedeni; İngilizce SMS'i düzenleyip kaydetme; takip ekranında mesaj başına dil ve
    provider'a ulaşan, her kişinin kendi dilindeki metinler.
  - `ab.spec.ts`: iki varyantla üretim, B'yi düzenleyip kaydetme, seçilen kişinin varyantını önizleme, onay; takip
    ekranında varyant bazında sonuçlar ve provider'a ulaşan, her kişinin kendi varyantındaki metinler.
  - `scheduled.spec.ts`: New York saatiyle planlanan gönderim (ekranda saat dilimi, sunucuda UTC, saatinden önce
    çağrı yok, iptal); geçmiş bir zamanın ekranda reddedilmesi.
  - `generation.spec.ts`: ekranda "Mock" modu; desteklenmeyen ve belirsiz brief'lerin listelenmesi.
  - `generation-leave.spec.ts`: üretim sürerken (kitle hazırlanırken ve içerik akarken) başka kampanyaya geçmek:
    istek iptal edilir, Claude çağrısı kesilir, kampanya kaydedilmez, açılan sayfa değişmez.
  - `monitoring.spec.ts`: gönderim sürerken takip isteklerinin düşmesi ve ağın dönmesi; panoda ve sistem
    sayfasında 429'lar, hazır olma ve provider karşılaştırması; cevap vermeyen metrics ve sağlık kontrolü karşısında
    sistem sayfası (eski "sağlıklı" durumu güncelmiş gibi göstermez).
  - `interface.spec.ts`: kaydedilmemiş düzenlemeyle sayfadan çıkış; olmayan kampanya adresi; Türkçe harflerin
    (ğ, İ, ş …) başka bir yazı tipine düşmeden arayüzün yazı tipiyle çizilmesi.

  Ortam:
  - Ayrı bir Docker projesinde çalışır (`campaign-composer-e2e`): kendi volume'leri vardır, host'a port açılmaz.
    Sonunda silinir; geliştirme verisine dokunmaz.
  - Mock provider burada hatasız çalışır; testler provider çağrılarını sayar.
  - Servisler, bağlandıkları veritabanının bu ortamınki olduğunu doğrulamadan başlamaz.
  - Kitle ve dil senaryoları bu veritabanına kendi alıcılarını yazar ve sonunda siler.

### Claude Code dosya koruması ve düzenleme sonrası kontrol

[.claude/settings.json](.claude/settings.json), proje içindeki `.env`, `.env.backup` ve `.env.production`
dosyaları için okuma/düzenleme yasağı içerir; `.env.example` kullanılabilir. Kişisel `settings.local.json`
değiştirilmez ve Git'e girmez. Bunlar Claude Code izin kurallarıdır; dolaylı dosya okuyan herhangi bir
terminal komutunu engelleyen işletim sistemi sandbox'ı değildir.

`Edit` veya `Write` sonrasında [check-after-edit.mjs](.claude/hooks/check-after-edit.mjs) çalışır:

| Düzenlenen dosya | Otomatik kontrol |
| --- | --- |
| PHP veya PHP bağımlılık/test ayarı | Pint + PHPUnit |
| Vue/TypeScript/JS/CSS, mock servis veya Node ayarı | ESLint + Prettier + Vitest |
| Ortak build/Compose ayarı, shell script veya diğer JSON ayarları | İki grup birlikte |
| Belgeler, session kayıtları, üretilen dosyalar | Test başlatılmaz |

Bu **isteğe bağlı geliştirme entegrasyonu**, host'ta Node 24 ve Docker gerektirir. Uygulamanın normal
`docker compose up` / `make test` kullanımı için host Node gerekmez. Hook, ilk kurulumda oluşan PHP/Node
bağımlılıkları ve mevcut Docker imajlarını kullanır; eksikse kendisi paket indirmek yerine kontrolün
çalışmadığını bildirir.
Node kontrolünden önce yalnız git dışındaki `node_modules/.vite-temp`, `.cache` ve `.vite` için eksik boş
mount dizinleri hazırlanır. Bu yollar dosya veya symlink ise kontrol durur; mevcut içerik değiştirilmez.
Cache verisi yine konteynerin geçici tmpfs alanına yazılır.

Kontroller her çağrıya özel geçici kaynaklarda çalışır. Kaynak salt okunurdur, `.env` boş bir dosyayla
maskelenir; test PostgreSQL'i ve cache/storage geçicidir. İnternete veya geliştirme yığınının ağına
bağlanılmaz; ücretli Claude çağrısı yapılmaz. Kontrol süresi 240 sn ile sınırlıdır; Claude hook sınırı
temizliğe pay bırakacak şekilde 300 sn'dir. Normal bitişte, hatada ve yakalanan iptalde kendi kaynaklarını
kaldırır; zorla süreç öldürme veya Docker'ın erişilemez olması halinde temizlik garanti değildir.

Başarısızlık Claude'a bildirilir; yapılmış düzenleme geri alınmaz. Terminalden veya başka bir editörden
yapılan değişiklikler bu hook'u tetiklemez. `make check`, `make e2e` ve CI ayrıca kullanılmaya devam eder.
Yüklü kurallar `/permissions`, hook `/hooks` üzerinden görülebilir. Karar ve kanıt: DECISIONS §27, PLAN
11 Aralık hook kaydı. [İzin kapsamı](https://code.claude.com/docs/en/permissions#read-and-edit),
[hook davranışı](https://code.claude.com/docs/en/hooks#posttooluse).

## Deneyler

Mimarinin iki varsayımı, üzerine özellik yazılmadan önce denendi; gönderim hattı da yük, hata ve çökme altında
denendi. Sonuçlar [docs/PLAN.md](docs/PLAN.md) Aşama 2, 3, 8, 10, 11, 15, 16 ve 18'de.

| Deney | Nasıl çalıştırılır |
| ----- | ------------------ |
| Atomik kuyruk | `make test` (`QueueAtomicityTest`) |
| Worker çökmesi (SIGKILL) | `tests/Experiments/worker-crash.sh [tries]` |
| Streaming (sahte Claude servisi ile) | Deney sayfası Aşama 6'da gerçek üretim ekranı gelince kaldırıldı; sonuçları PLAN Aşama 3'te |
| Gönderim: yük, hata, çökme, hız sınırı, A/B ve dil | `tests/Experiments/delivery-load.sh` |
| Zamanlanmış gönderim ve yeniden başlatma | `tests/Experiments/scheduled-restart.sh`; A/B kampanyasıyla: `AB=1` |
| Yanlış veritabanına giden eski ayarlar | `tests/Experiments/wrong-database.sh` |
| Temiz cache ile gerçek lint/test hook'u | `node tests/Experiments/hook-clean.mjs`; kurulu bağımlılıklar ve Node 24 gerekir. Geçici kaynak kopyasında iki kez çalışır, geliştirme yığınını kullanmaz |
| Gerçek Claude: canlı değerlendirme (ücretli, 1 $ sınırlı) | `CONFIRM_REAL_CLAUDE=1 tests/Experiments/claude-real.sh`. Ücretsiz prova: `TRIAL_MODE=fake`; daha düşük bütçe: `LIVE_EVAL_BUDGET_USD` |

Canlı değerlendirmede dil/akıcılık birkaç kelime aranarak otomatik onaylanmaz. Teknik kontroller geçse bile
üretilen bütün TR/EN alanlarının incelemesi bitene kadar sonuç `REVIEW REQUIRED` (çıkış 6) olur.
Kayıt klasöründeki her `<run>-language.json` dosyasında, metinleri değiştirmeden her alanın `verdict`
değerini `pass` veya `fail` yapıp `reason` alanına gerekçeyi yazın. Ardından kayıtları API kullanmadan inceleyin:

```bash
docker compose run --rm --no-deps --entrypoint php app tests/Experiments/LiveEval/review.php storage/experiments/claude-real/KAYIT_KLASORU
```

Komut modeli çağırmaz, veritabanına bağlanmaz ve Laravel'i başlatmaz. Eksik inceleme çıkış 6, geçersiz kayıt
veya başarısız kontrol çıkış 1, tamamlanmış başarılı inceleme çıkış 0 verir. `reviewed-result.txt` ve
`reviewed-results.jsonl` ayrı yazılır; ilk rapor, çağrı günlükleri ve bütçe değişmez. Bu inceleme yalnız kayıtlı
model/backend sonuçlarını tamamlar; diğer deney hatalarını veya bütçe sorunlarını kapatmaz.

Kayıtlar `storage/experiments/` altında kalır (git'te değil). Ayrıntılar:

- **`delivery-load.sh`:**
  - Ayrı ve geçici bir yığında, demo verisinin tamamıyla iki A/B kampanyası gönderir.
  - Onaydan sonra herkesin dili tersine çevrilir ve SMS izinleri geri çekilir.
  - Worker'lar SIGKILL ile öldürülür; app ve worker'lar yeniden başlar.
  - Onaylanan dil, varyant ve metnin korunduğunu da kontrol eder.
  - Ayarlar ortam değişkeniyle verilir: `QUEUE_WORKERS=8 PROVIDER_FAIL_RATE=0.25 …`.
- **`scheduled-restart.sh`:**
  - Ayrı ve geçici bir yığında 90 sn sonrasına bir kampanya planlar.
  - Saatinden önce bütün yığın kapatılıp açılır.
  - `AB=1` ile: varyantların yeniden başlatmadan sonra değişmediği ve provider'a her mesajın kendi varyantıyla
    ulaştığı da kontrol edilir.
- **`wrong-database.sh`:** Geçici bir veritabanı sunucusunda çalışır. Uçtan uca servisler ve testler hiçbir şey
  yazmadan durmalıdır.
- **`claude-real.sh`:**
  - Ayrı ve geçici bir yığında, `.env`'deki anahtarla çalışır.
  - 8 senaryo ve 10 koşu; beklenen sonuçlar önceden yazılmıştır (`tests/Experiments/LiveEval/live-eval.json`).
  - Bir koşu tarayıcıda A/B kampanyası üretir, B'nin İngilizce SMS'ini düzenler ve onaylar. Sonra mesajın mock
    provider'a kişinin dili ve varyantıyla ulaştığını kontrol eder.
  - Her koşudan önce en kötü maliyeti ayırır. Bütçeye sığmayan koşuyu başlatmaz (NOT RUN); hiçbir koşuyu
    tekrarlamaz.
  - Çağrı günlüğü yoksa, boş, bozuk ya da eksikse koşu ayrılan bütçesinin tamamı sayılır ve yeni çağrı yapılmaz.
  - Modelin ve backend'in sonucunu ayrı yazar. Tutmayan koşuda FAIL yazar ve 1 ile çıkar.
  - Kayıtları `storage/experiments/claude-real/` altındadır.

## AI araçlarının kullanımı

Claude ile yapılan çalışma oturumlarının kayıtları [ai-sessions/](ai-sessions/README.md) dizinindedir. `/export`
çıktıları ile yerel oturum kaydından çıkarılan metinler ayrı belirtilir; anahtarlar ve kişisel bilgiler temizlendi.
05 ve 09'un eksik `/export` karşılıkları, 11 Aralık'ta eski kayıtlar Claude Code'da yeniden açılarak tamamlandı
(11'in altı bölümü ve 12). Oturumun son kapanışı da 13–14'tedir. İşlem ağ kapalıyken yerleşik `/export`
komutuyla yapıldı; yeni model çağrısı yapılmadı. Yöntem ve kapsam kontrolü arşiv dizininde açıklanır.
AI çıktısı şu yollarla denetlendi:

- **Kararların kaydı.** Tasarım kararları ve dayanakları DECISIONS'ta tutulur. Kullanıcının kararları ile
  teknik uygulama notları ayrı belirtilir; değişen kararlar tarihleriyle açıklanır.
- **Kanıt olmadan "bitti" yok.** PLAN'daki bir madde ancak test ya da komut gerçekten çalıştıktan sonra, komut,
  tarih ve sonuçla işaretlendi. Çalıştırılmayan kısım öyle yazıldı.
- **Hata önce testle gösterildi.** Bulunan hataların çoğu, düzeltmeden önce düşen bir testle gösterildi.
- **Varsayımlar denendi.** Mimarinin varsayımları özellikten önce denendi (atomik kuyruk, worker çökmesi,
  streaming). Gönderim hattı yük, hata ve çökme altında denendi.
- **Bağımsız inceleme.** Kullanıcı ayrıca Codex'e bağımsız inceleme yaptırdı. Bulunan hatalar önce bizim ağaçta
  gösterildi, sonra düzeltildi (PLAN Aşama 18).
- **Gerçek modelin sınanması.** Gerçek model, beklenen sonuçları önceden yazılmış ve bütçesi sınırlı bir canlı
  değerlendirmeyle sınandı. Modelin doğruluğu ile backend'in koruması ayrı ayrı değerlendirildi.

## Değerlendirme başlıklarına göre

| Başlık | Nereye bakılmalı |
| ------ | ---------------- |
| LLM entegrasyonu | `app/Generation/`, `app/Audience/SegmentRule.php`; [DECISIONS.md](DECISIONS.md) §13–15, §20; sahte Claude servisi; canlı değerlendirme |
| Mimari ve kararlar | [Mimari özeti](#mimari-özeti); [DECISIONS.md](DECISIONS.md) §1 ve her kararın gerekçesi |
| Backend güvenilirliği | `app/Delivery/`, `app/Campaigns/CampaignReview.php`; [DECISIONS.md](DECISIONS.md) §16–19, §21, §24; [Deneyler](#deneyler) |
| Frontend | `resources/js/`; [DECISIONS.md](DECISIONS.md) §22; e2e testleri |
| Test ve kod kalitesi | [Test ve kalite](#test-ve-kalite); `make check`; CI |

## Durum

Aşamaların durumu ve kanıtları [docs/PLAN.md](docs/PLAN.md), kabul senaryolarının durumu
[docs/ACCEPTANCE.md](docs/ACCEPTANCE.md) dosyasındadır.

**Bonuslar:** Dördü de yapıldı (B-1–B-4, [Bonuslar](#bonuslar)); atlanan bonus yok.

**Bilinen sınırlamalar:**

- **Gerçek Claude ile yapılan değerlendirmelerin sınırı:**
  - İlk teslimde Aşama 9 (2026-12-03) ve canlı değerlendirme (2026-12-05); feedback sonrasındaki
    11 Aralık koşusu [Test ve kalite](#test-ve-kalite) bölümünde ayrı kayıtlıdır.
  - Canlı değerlendirmede 10 koşu ve 16 çağrının hepsi beklenen sonucu verdi (yaklaşık 0,109 $). Her senaryo bir
    kez koştu; ikisi önceden kararlaştırılmış birer tekrarla.
  - Bu bir örnektir; modelin ne sıklıkla hata yaptığını ölçmez ([docs/PLAN.md](docs/PLAN.md) Aşama 18,
    [DECISIONS.md](DECISIONS.md) §20).
  - Kullanıcının yaptırdığı bağımsız Codex incelemesi de (2026-12-04) A/B ve iki dili gerçek Claude ile denemişti. O
    Codex'in koşusudur; kanıtları bu repoda değil.
- Gerçek bir 429, 529 ya da 5xx Claude hatası üretilemedi; bu durumlar SDK'nın HTTP katmanı taklit edilerek test
  edildi (§20).
- Yük deneyinin 3. çalıştırmasındaki hatanın nedeni bulunamadı (§18).
- Metrics ve health'in bilinen sınırlamaları §21'de.
- A/B sonuçları yalnızca teslim sonuçlarıdır; mock provider açılma ve tıklama bildirmez (§25).
- Arayüz ekran okuyucuyla ve gerçek bir mobil cihazda denenmedi (§22).
- Oturum açma yoktur; uygulama yalnızca bu makineden erişilir (§16).
