# Smart Campaign Composer

Pazarlamacının doğal dilde yazdığı kampanya brief'ini Claude ile **hedef kitle kuralına** ve **SMS / e-posta
taslaklarına** çeviren bir uygulama. Çıktılar backend'de doğrulanır ve insan onayına sunulur. Onaylanan mesajlar
kuyruk üzerinden mock provider'a gönderilir ve gönderim canlı izlenir. Claude önerir, son kararı insan verir.

> **Durum:** Aşama 0–19 tamamlandı. Çekirdek akış:
> - kitle kuralı ve sayımı;
> - Claude ile kitle ve içerik üretimi (varsayılan sahte servis; gerçek anahtarla iki deneme turu: 2026-12-03, en az
>   0,0359 $; teslimden önce canlı değerlendirme, 2026-12-05, yaklaşık 0,109 $);
> - taslağın kaydı, düzenlenmesi, önizlenmesi ve incelenen kitleye bağlı onayı;
> - kuyruk üzerinden mock provider'a gönderim, yeniden deneme ve kanal başına hız sınırı (saniyede en çok 100; ayarla
>   yükseltilemez);
> - canlı takip, metrics, health ve arayüz.
>
> Dört bonusun dördü de yapıldı:
> - CI (B-4): her push ve pull request'te `make check` ve `make e2e` GitHub Actions'ta çalışır;
> - zamanlanmış gönderim (B-1): onayda gönderim ileri bir tarih ve saate planlanabilir, saati gelmeden iptal
>   edilebilir ([DECISIONS.md](DECISIONS.md) §24);
> - A/B varyantları (B-2): bir kampanya iki içerik varyantıyla onaylanabilir; kitle kişi bazında yarıya bölünür ve
>   sonuçlar varyant bazında görünür (§25);
> - kullanıcının diline göre içerik (B-3): Claude her içeriği Türkçe ve İngilizce yazar; her alıcı kayıtlı diline göre
>   birini alır, dili boş ya da desteklenmiyorsa Türkçe. Önizleme kişinin alacağı dili gösterir (§26).
>
> A/B ve iki dil istemleri sahte Claude servisiyle test edildi; teslimden önce 1 $ sınırlı canlı değerlendirmede
> gerçek Claude ile de denendi (aşağıda).
> Yetişmeyenler ve bilinen sınırlamalar aşağıdaki [Durum](#durum) bölümünde, aşamalar ve kanıtları
> [docs/PLAN.md](docs/PLAN.md) dosyasında.

## Belgeler

| Belge                                          | İçerik                                                                                |
| ---------------------------------------------- | ------------------------------------------------------------------------------------- |
| [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md)   | Şartname maddeleri, belirsizlikler, teknoloji seçimlerimiz ve henüz açık öneriler     |
| [docs/PLAN.md](docs/PLAN.md)                   | Sıralı geliştirme aşamaları, kapsamları ve tamamlanma kanıtları                       |
| [docs/ACCEPTANCE.md](docs/ACCEPTANCE.md)       | Kullanıcı akışları ve hata senaryoları için beklenen davranışlar ve doğrulama durumu  |
| [DECISIONS.md](DECISIONS.md)                   | Verilmiş kararlar ve gerekçeleri                                                      |
| [ai-sessions/](ai-sessions/README.md)          | Claude oturum export'ları                                                             |

## Hızlı başlangıç

Gereksinim: Docker Engine 25+ ve Docker Compose v2. Makinede PHP ya da Node kurulu olması gerekmez.

```bash
cp .env.example .env    # isteğe bağlı: gerçek Claude için ANTHROPIC_MODE=real ve ANTHROPIC_API_KEY
docker compose up       # ya da arka planda: make up
```

Uygulama <http://localhost:8000> adresinde açılır; yalnızca bu makineden erişilir (port `127.0.0.1`'e bağlı) ve API
başka sitelerden gelen yazma isteklerini reddeder ([DECISIONS.md](DECISIONS.md) §16). İlk açılışta şunlar otomatik yapılır: Composer bağımlılıkları,
`npm ci` ve Vite build, `.env` ile `APP_KEY` oluşturma, veritabanı migration'ları ve demo verisi. İlk açılış
internet bağlantısı ister: Docker imajları, Composer ve npm paketleri indirilir. Yazı tipi repodadır, build sırasında
indirilmez.

Sol menüde üç ekran vardır: yeni kampanya (brief'ten üretim), kampanyalar (`/campaigns`) ve sistem durumu
(`/system`). Üretimde "A/B testi" seçilirse Claude iki içerik varyantı yazar. İkisi de düzenlenip önizlenir ve
birlikte onaylanır; onayda kitle kişi bazında yarıya bölünür ve herkes iki kanalda da aynı varyantı alır. Claude
her metni Türkçe ve İngilizce yazar; önizleme, seçilen kişinin hangi dilde alacağını ve nedenini gösterir.

Onaylanan kampanyanın mesajları mock provider'a gider; gönderim `/campaigns/{id}/delivery` ekranında izlenir. Onayda
gönderim hemen başlatılabilir ya da ileri bir tarih ve saate (1 dakika – 30 gün) planlanabilir. Saat, tarayıcının
saat dilimine göre seçilir ve ekranda bu dilim yazar. Planlanan gönderim, saati gelene kadar takip ekranından iptal
edilebilir.
Provider'ın aldıkları <http://localhost:8090/v1/messages> adresinde (`?campaign_id=` ile süzülür), çağrı
istatistikleri <http://localhost:8090/_stats> adresinde görünür. Provider hataları `PROVIDER_*` ortam
değişkenleriyle ya da `PUT /_control` ile açılır (`docker/mock-provider/provider.mjs`).

## Claude: mock ve gerçek mod

Hangi modelle üretileceğini `.env`'deki `ANTHROPIC_MODE` belirler ([DECISIONS.md](DECISIONS.md) §20):

- `fake` (varsayılan): yığındaki sahte Claude servisi (`fake-anthropic`). Anahtar gerekmez, ücret yoktur.
- `real`: Claude API, `ANTHROPIC_API_KEY` ile. Model `ANTHROPIC_MODEL` (varsayılan `claude-sonnet-5-5`).
  Değiştirdikten sonra `make restart`.

Üretim ekranı hangi modda olunduğunu gösterir. Gerçek modda anahtar yoksa ya da hatalıysa, Claude 429 ya da başka
bir hata verirse anlaşılır bir hata görünür; uygulama hiçbir zaman sessizce sahte servise dönmez. Anahtar yalnızca
backend'de okunur, sayfaya ve ön yüz paketine girmez. Testler ve `make e2e` her zaman sahte servisle çalışır.

### Sahte servisin tanıdığı brief'ler

Uygulama sahte servise de resmî SDK üzerinden, gerçek API'ye bağlanır gibi bağlanır. Sahte servis yalnızca aşağıdaki
brief'leri tanır (büyük/küçük harf ve boşluk farkı önemsiz). Başka her brief için bunu desteklemediğini söyleyen bir
hata döner.

| Brief                                                                                                                                 | Sonuç                          |
| ------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------ |
| Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun. | İstanbul, 30 gün (şartnamenin örneği) |
| Son 14 günde sepetine ürün ekleyip alışveriş yapmayan Ankara'daki kullanıcılara ücretsiz kargo hatırlatması gönder.                    | Ankara, 14 gün                 |
| Son 7 günde alışveriş yapan kullanıcılara teşekkür mesajı gönder.                                                                     | Son 7 günde alışveriş yapanlar |
| İstanbul'da yaşayan 30 yaş üstü kullanıcılara yeni sezon indirimini duyur.                                                            | Desteklenmeyen istek (yaş)     |
| Sadık müşterilere bir şeyler gönder.                                                                                                  | Belirsiz kitle ve teklif       |

Hata durumlarını elle denemek için tanınan bir brief'in sonuna şu işaretlerden biri eklenebilir: `#invalid-rule`
(geçersiz kural; içerik çağrısı yapılmaz), `#invalid-draft` (şemaya uymayan taslak), `#unknown-variable`
(`{{discount_code}}`), `#too-long` (değerler yerleşince 160'ı aşan SMS), `#max-tokens` (model uzunluk sınırına
takılır), `#drop` (bağlantı yanıtın ortasında kopar), `#slow-audience` (kitle yanıtı 3 sn gecikir). Sahte servis
yaptığı çağrıları ve nasıl bittiklerini `GET /calls` ile listeler (e2e testleri için).

> Linux'ta konteynerler varsayılan olarak UID/GID `1000` ile çalışır. Kullanıcınızın UID'i farklıysa `make up`
> kullanın (UID'inizi kendisi geçirir) ya da `HOST_UID` / `HOST_GID` ortam değişkenlerini export edin.

## Demo verisi ve referans tarihi

- **Alıcılar:** İlk açılışta 3.330 sahte alıcı ve alışveriş geçmişleri (sepete ekleme ve satın alma) yüklenir:
  3.000 Türkçe, 300 İngilizce (`en`, `en-GB`, `en-US`, `EN`) ve dili boş ya da desteklenmeyen 30 kişi (boş, `de`,
  `fr-FR`, `es`; bunlara Türkçe gider). Telefonlar `+999` ile başlar, e-postalar `example.com` alan adındadır; hepsi
  mock veridir.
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

Mimari kararlar [DECISIONS.md](DECISIONS.md) §1'de. Hedeflenen akış (ayrıntısı [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md) dosyasında):

```
brief ─► Claude: segment kuralı (JSON) ─► backend doğrulaması ─► kitle sayıları
      ─► Claude: SMS / e-posta taslakları (JSON, stream) ─► backend doğrulaması
      ─► kampanya olarak kayıt (revizyon 1) ─► önizleme / düzenleme (yeni revizyonlar)
      ─► insan onayı (incelenen revizyon ve kitle; onaylanan kitle saklanır)
      ─► kuyruk ─► mock provider ─► canlı takip (dashboard polling)
```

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

### API (şu an)

| Endpoint                   | Ne yapar                                                                                                      |
| -------------------------- | ------------------------------------------------------------------------------------------------------------- |
| `POST /api/audience/count` | Kuralın eşleşen, ulaşılabilir, SMS ve e-posta sayılarını ve demo referans tarihini döndürür. Kural biçimi [DECISIONS.md](DECISIONS.md) §13'te. |
| `POST /api/generations`    | Brief'ten kitle ve taslak üretir; NDJSON akışı (`audience`, `delta`, `done` ya da `error`). Tamamlanan taslak kampanya olarak kaydedilir. Metinler Türkçe ve İngilizcedir (`delta`'da `language`). `ab_test: true` ile Claude iki varyant (A ve B) yazar. Ayrıntı [DECISIONS.md](DECISIONS.md) §15–16, §25 ve §26'da. |
| `GET /api/campaigns`, `GET /api/campaigns/{id}` | Kampanyalar, en yenisi önce, 20'şerlik sayfalarla (`?page=`, `?status=draft\|approved`); `meta`'da sayfa sayısı ve bütün kampanyalar için toplam, taslak ve onaylı sayıları. Bir kampanyanın son revizyonu, kitlesi ve kitle sürümü, kontrolleri, onaylanabilirliği ve önizleme için örnek kişiler. İngilizce metinler `revision.en` ve `checks.en` altında; `audience.languages` dil başına kişi sayısı. A/B kampanyasında B varyantı (`revision.b`, `checks_b`) ve kitlenin varyantlara bölünmesi (`split`). `?audience_since=` ile incelenen sürümden bu yana kitlede ne değiştiği |
| `POST /api/campaigns/{id}/revisions` | Düzenlemeyi yeni revizyon olarak kaydeder (`base_revision` ile; başkası arada kaydettiyse 409). İngilizce metinler `en` altında gönderilir. A/B kampanyasında B varyantı da `b` altında gönderilir |
| `POST /api/campaigns/{id}/preview` | Ekrandaki metni kontrol eder ve seçilen kişinin değerleriyle, kişinin alacağı dilde doldurur; metin kaydetmez. Kişinin dilini (`language`: dil, kayıtlı dil, varsayılan mı) döndürür. A/B kampanyasında iki varyantı ve kişinin alacağı varyantı da döndürür |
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
- Zamanlanmış gönderim testleri (`ScheduledDeliveryTest`, `ScheduleCancellationRaceTest`): saat testin
  kontrolündedir. Saatinden önce çağrı olmadığı, sürenin planlanan saatte başladığı ve iptalin hepsi-ya-da-hiçbiri
  işlediği sınanır. İptal ile o saatte çalışan worker iki ayrı süreçte yarıştırılır ([DECISIONS.md](DECISIONS.md)
  §24).
- A/B testleri (`AbVariantTest`): iki varyantın üretimi, düzenlenmesi, kontrolü ve onayı; demo verisinde her kişinin
  tek bir varyant aldığı ve bölmenin dengeli olduğu; yeniden denemede varyantın değişmediği; planlı A/B kampanyasının
  iptali ([DECISIONS.md](DECISIONS.md) §25).
- Dil testleri (`tests/Unit/LanguageTest.php`, `tests/Feature/LanguageTest.php`): `locale`'in dile çevrilmesi, dilin
  kitle sürümüne girmesi (eski sürümler değişmeden), her dilin kendi alıcılarıyla kontrolü, her kişiye kendi dilinde
  gönderim, onaydan sonra değişen dilin mesajı değiştirmemesi, A/B ile planlı gönderimde dil
  ([DECISIONS.md](DECISIONS.md) §26).
- `node tests/Browser/generation-check.mjs` (`make up` açıkken; makinede Node 24 ve Google Chrome gerekir):
  üretim akışının tarayıcı kontrolü. **Geliştirme verisine yazar** (kampanya oluşturur). Kullanıcı testlerin
  geliştirme verisine dokunmamasını istediği için çalıştırılmıyor; ana akış `make e2e` ile ayrı veride sınanıyor.
- `make e2e`: Playwright testleri (25 test; gerçek Claude ekran testi yalnızca deneme betiğiyle çalışır):
  - `delivery.spec.ts`: örnek brief, SMS'i düzenleme, onay, takip ekranı ve provider'a ulaşan 2 SMS ile 2 e-posta;
    cevabı kaybolan onay, gönderim sırasında yenileme ve kapanan sekme; 40 aile emojili konu ve 12.000 "ğ"li gövde.
  - `campaign.spec.ts`: yenileme, düzenleme, önizleme, geçersiz düzenleme; iki sekme ve çift tık; inceleme sonrası
    değişen kitle; başka origin'lerden onay ve düzenleme denemesi.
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

  Ortam: ayrı bir Docker projesinde (`campaign-composer-e2e`, kendi volume'leri, host'a port açmadan) çalışır
  ve sonunda silinir; geliştirme verisine dokunmaz. Servisleri, bağlandıkları veritabanının bu ortamınki
  olduğunu doğrulamadan başlamaz. Kitle ve dil senaryoları bu veritabanına kendi alıcılarını yazar ve sonunda siler.

## Deneyler

Mimarinin iki varsayımı, üzerine özellik yazılmadan önce denendi; gönderim hattı da yük, hata ve çökme altında
denendi. Sonuçlar [docs/PLAN.md](docs/PLAN.md) Aşama 2, 3, 8, 10, 11, 15 ve 16'da.

| Deney                                   | Nasıl çalıştırılır                                                                                                                              |
| --------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| Atomik kuyruk                           | `make test` (`QueueAtomicityTest`)                                                                                                              |
| Worker çökmesi (SIGKILL)                | `tests/Experiments/worker-crash.sh [tries]`                                                                                                     |
| Streaming (sahte Claude servisi ile)    | Deney sayfası Aşama 6'da gerçek üretim ekranı gelince kaldırıldı; sonuçları PLAN Aşama 3'te                                                     |
| Gönderim: yük, hata, çökme, hız sınırı, A/B ve dil  | `tests/Experiments/delivery-load.sh` (ayrı ve geçici yığında, demo verisinin tamamı, iki A/B kampanyası; onaydan sonra herkesin dili tersine çevrilir ve SMS izinleri geri çekilir; worker'lar SIGKILL ile öldürülür, app ve worker'lar yeniden başlar. Onaylanan dil, varyant ve metnin korunduğunu da kontrol eder. Ayarlar ortam değişkeniyle: `QUEUE_WORKERS=8 PROVIDER_FAIL_RATE=0.25 …`. Kayıtları `storage/experiments/`'te kalır) |
| Zamanlanmış gönderim ve yeniden başlatma | `tests/Experiments/scheduled-restart.sh` (ayrı ve geçici yığında; 90 sn sonrasına planlanan kampanya, saatinden önce bütün yığın kapatılıp açılır; kayıtları `storage/experiments/`'te kalır). `AB=1` ile A/B kampanyası: varyantların yeniden başlatmadan sonra değişmediği ve provider'a her mesajın kendi varyantıyla ulaştığı da kontrol edilir |
| Yanlış veritabanına giden eski ayarlar  | `tests/Experiments/wrong-database.sh` (geçici bir veritabanı sunucusunda; uçtan uca servisler ve testler yazmadan durmalı)                       |
| Gerçek Claude: canlı değerlendirme (ücretli, 1 $ sınırlı) | `CONFIRM_REAL_CLAUDE=1 tests/Experiments/claude-real.sh` (ayrı ve geçici yığında; `.env`'deki anahtarla). Beklenen sonuçları önceden yazılmış 8 senaryo, 10 koşu (`tests/Experiments/LiveEval/live-eval.json`). Bir koşu tarayıcıda A/B kampanyası üretir, B'nin İngilizce SMS'ini düzenler, onaylar ve mock provider'a kişinin dili ve varyantıyla ulaştığını kontrol eder. Her koşudan önce en kötü maliyeti ayırır; bütçeye sığmayanı başlatmaz (NOT RUN), hiçbir koşuyu tekrarlamaz. Çağrı günlüğü yok, boş, bozuk ya da eksikse koşu ayrılan bütçesinin tamamı sayılır ve yeni çağrı yapılmaz. Model ve backend sonucunu ayrı yazar; tutmayan koşuda FAIL yazar ve 1 ile çıkar. Kayıtlar `storage/experiments/claude-real/` altında. Ücretsiz prova: `TRIAL_MODE=fake`; daha düşük bütçe: `LIVE_EVAL_BUDGET_USD` |

## Durum

Aşamaların durumu ve kanıtları [docs/PLAN.md](docs/PLAN.md), kabul senaryolarının durumu
[docs/ACCEPTANCE.md](docs/ACCEPTANCE.md) dosyasındadır.

**Bonuslar:** Dördü de yapıldı (B-1–B-4, yukarıdaki özet); atlanan bonus yok.

**Yetişmeyenler ve bilinen sınırlamalar:**

- Gerçek Claude ile iki deneme turu yapıldı: Aşama 9'da (2026-12-03) ve teslimden önce canlı değerlendirmede
  (2026-12-05). Canlı değerlendirmede 10 koşu ve 16 çağrının hepsi beklenen sonucu verdi (yaklaşık 0,109 $). Her
  senaryo bir kez, ikisi önceden kararlaştırılmış birer tekrarla koştu. Bu bir örnektir; modelin ne sıklıkla hata
  yaptığını ölçmez ([docs/PLAN.md](docs/PLAN.md) Aşama 18, [DECISIONS.md](DECISIONS.md) §20). Kullanıcının
  yaptırdığı bağımsız Codex incelemesi de (2026-12-04) A/B ve iki dili gerçek Claude ile denemişti; o Codex'in
  koşusudur, kanıtları bu repoda değil.
- Gerçek bir 429, 529 ya da 5xx Claude hatası üretilemedi; bu durumlar SDK'nın HTTP katmanı taklit edilerek test
  edildi (§20).
- Yük deneyinin 3. çalıştırmasındaki hatanın nedeni bulunamadı (§18).
- Metrics ve health'in bilinen sınırlamaları §21'de.
- A/B sonuçları yalnızca teslim sonuçlarıdır; mock provider açılma ve tıklama bildirmez (§25).
- Arayüz ekran okuyucuyla ve gerçek bir mobil cihazda denenmedi (§22).
- Oturum açma yoktur; uygulama yalnızca bu makineden erişilir (§16).
- Oturum export'ları: Aşama 4–7 ile Aşama 8, 10 ve 11'in ilk turu hiçbir `/export`'ta yoktu; son oturumun
  `/export`'tan sonraki kısmı (canlı değerlendirme ve bütçe düzeltmesi) da yoktu. Bu iki kısım gerçek yerel oturum kaydından çıkarıldı ve
  öyle etiketlendi (05, 07); ikincisi sonra kullanıcının `/export`'uyla da alındı (08). Diğerleri `/export`'larda
  ([ai-sessions/README.md](ai-sessions/README.md)).
