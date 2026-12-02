# Smart Campaign Composer

Pazarlamacının doğal dilde yazdığı kampanya brief'ini Claude ile **hedef kitle kuralına** ve **SMS / e-posta
taslaklarına** çeviren bir uygulama. Çıktılar backend'de doğrulanır ve insan onayına sunulur. Onaylanan mesajlar
kuyruk üzerinden mock provider'a gönderilir ve gönderim canlı izlenir. Claude önerir, son kararı insan verir.

> **Durum:** Aşama 0–6 tamamlandı: proje iskeleti, gereksinim belgeleri, atomik kuyruk ve streaming deneyleri,
> alıcı verisi ve seed, kitle kuralı ve sayımı, mock LLM ile kitle ve içerik üretimi. Taslağın kaydı, onayı ve
> gönderimi henüz yok. Aşamalar ve kanıtları için [docs/PLAN.md](docs/PLAN.md) dosyasına bakın.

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
cp .env.example .env    # isteğe bağlı: ANTHROPIC_API_KEY değerini girin
docker compose up       # ya da arka planda: make up
```

Uygulama <http://localhost:8000> adresinde açılır. İlk açılışta şunlar otomatik yapılır: Composer bağımlılıkları,
`npm ci` ve Vite build, `.env` ile `APP_KEY` oluşturma, veritabanı migration'ları ve demo verisi. Mock provider
(Aşama 8) henüz eklenmedi.

## Mock LLM ve örnek brief'ler

Şimdilik içerik gerçek Claude ile değil, yığındaki sahte Claude servisiyle (`fake-anthropic`) üretilir. Uygulama
ona resmî SDK üzerinden gerçek API'ye bağlanır gibi bağlanır; `.env`'de key olsa da gerçek API çağrılmaz (Aşama 9'a
kadar). Sahte servis yalnızca aşağıdaki brief'leri tanır (büyük/küçük harf ve boşluk farkı önemsiz). Başka her brief
için bunu desteklemediğini söyleyen bir hata döner.

| Brief                                                                                                                                 | Sonuç                          |
| ------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------ |
| Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun. | İstanbul, 30 gün (şartnamenin örneği) |
| Son 14 günde sepetine ürün ekleyip alışveriş yapmayan Ankara'daki kullanıcılara ücretsiz kargo hatırlatması gönder.                    | Ankara, 14 gün                 |
| Son 7 günde alışveriş yapan kullanıcılara teşekkür mesajı gönder.                                                                     | Son 7 günde alışveriş yapanlar |
| İstanbul'da yaşayan 30 yaş üstü kullanıcılara yeni sezon indirimini duyur.                                                            | Desteklenmeyen istek (yaş)     |

Hata durumlarını elle denemek için tanınan bir brief'in sonuna şu işaretlerden biri eklenebilir: `#invalid-rule`
(geçersiz kural; içerik çağrısı yapılmaz), `#invalid-draft` (şemaya uymayan taslak), `#unknown-variable`
(`{{discount_code}}`), `#too-long` (değerler yerleşince 160'ı aşan SMS), `#max-tokens` (model uzunluk sınırına
takılır), `#drop` (bağlantı yanıtın ortasında kopar).

> Linux'ta konteynerler varsayılan olarak UID/GID `1000` ile çalışır. Kullanıcınızın UID'i farklıysa `make up`
> kullanın (UID'inizi kendisi geçirir) ya da `HOST_UID` / `HOST_GID` ortam değişkenlerini export edin.

## Demo verisi ve referans tarihi

- **Alıcılar:** İlk açılışta 3.000 sahte alıcı ve alışveriş geçmişleri (sepete ekleme ve satın alma) yüklenir.
  Telefonlar `+999` ile başlar, e-postalar `example.com` alan adındadır; hepsi mock veridir.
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
| `make lint`    | Pint, ESLint ve Prettier kontrolü (`make format` düzeltir)            |
| `make analyse` | Larastan (level 8) ve `vue-tsc` tip kontrolü                          |
| `make check`   | Tüm kalite kapıları: lint, analyse ve test                            |
| `make vite`    | Static build yerine HMR'lı Vite dev server (<http://localhost:5173>)  |
| `make restart` | Web sunucusunu, queue worker'ı ve sahte Claude servisini yeniden başlatır |
| `make shell`   | `app` konteynerinde shell açar                                        |

## Mimari özeti

Mimari kararlar [DECISIONS.md](DECISIONS.md) §1'de. Hedeflenen akış (ayrıntısı [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md) dosyasında):

```
brief ─► Claude: segment kuralı (JSON) ─► backend doğrulaması ─► kitle sayıları
      ─► Claude: SMS / e-posta taslakları (JSON, stream) ─► backend doğrulaması
      ─► önizleme / düzenleme ─► insan onayı
      ─► kuyruk ─► mock provider ─► canlı takip (dashboard polling)
```

Servisler:

| Servis          | Rol                                                                                                   |
| --------------- | ----------------------------------------------------------------------------------------------------- |
| `app`           | Laravel 13 / PHP 8.4. `/api/*` altındaki JSON API'yi ve Vue SPA'yı **aynı origin'den** sunar          |
| `queue`         | Aynı kod ve imajla çalışan Laravel database queue worker'ı (`php artisan queue:work`)                 |
| `fake-anthropic` | Sahte Claude servisi (mock LLM). Gerçek Messages API'nin biçiminde yanıt verir; SDK üzerinden çağrılır |
| `mock-provider` | Henüz yok (Aşama 8). Gerçek bir SMS/e-posta sağlayıcısını taklit eden ayrı HTTP servisi               |
| `db`            | PostgreSQL 18. Uygulama verisi, kuyruk tabloları ve ayrı test veritabanı (`campaign_composer_test`)   |
| `assets`        | Tek seferlik iş: `npm ci` ve `vite build` çalıştırıp çıkar. Laravel `public/build` dizinini sunar     |
| `vite`          | Yalnızca `make vite` ile açılır. HMR'lı geliştirme sunucusu                                           |

### API (şu an)

| Endpoint                   | Ne yapar                                                                                                      |
| -------------------------- | ------------------------------------------------------------------------------------------------------------- |
| `POST /api/audience/count` | Kuralın eşleşen, ulaşılabilir, SMS ve e-posta sayılarını ve demo referans tarihini döndürür. Kural biçimi [DECISIONS.md](DECISIONS.md) §13'te. |
| `POST /api/generations`    | Brief'ten kitle ve taslak üretir; NDJSON akışı (`audience`, `delta`, `done` ya da `error`). Ayrıntı [DECISIONS.md](DECISIONS.md) §15'te. |

### Dizin yapısı (özet)

```
app/                 Laravel uygulama kodu
resources/js/        Vue 3 + TypeScript SPA (giriş noktası: app.ts)
resources/views/     SPA'nın HTML kabuğu (app.blade.php)
routes/api.php       JSON API
routes/web.php       SPA catch-all rotası (/api ve /up hariç)
docker/              PHP imajı, entrypoint, PostgreSQL init script'leri ve sahte Claude servisi
docs/                Gereksinimler, plan ve kabul kriterleri
tests/               PHPUnit testleri (Feature / Unit), ortak test örnekleri (Fixtures), tarayıcı kontrolü
ai-sessions/         Claude oturum export'ları
```

## Test ve kalite

- `make test`, ayrı bir PostgreSQL test veritabanında (`campaign_composer_test`) ve geliştirme veritabanına
  bağlanamayan bir test rolüyle çalışır. Ağa çıkmaz: Claude yerine SDK'nın HTTP katmanında hazır yanıtlar
  kullanılır. Frontend testleri Vitest ile aynı komutta çalışır.
- Tarayıcı kontrolü (`make up` açıkken): `node tests/Browser/generation-check.mjs` (makinede Node 24 ve Google
  Chrome gerekir). Uçtan uca Playwright akışı Aşama 8'de eklenecek.

## Deneyler

Mimarinin iki varsayımı, üzerine özellik yazılmadan önce denendi. Sonuçlar [docs/PLAN.md](docs/PLAN.md) Aşama 2 ve
3'te.

| Deney                                   | Nasıl çalıştırılır                                                                                                                              |
| --------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| Atomik kuyruk                           | `make test` (`QueueAtomicityTest`)                                                                                                              |
| Worker çökmesi (SIGKILL)                | `tests/Experiments/worker-crash.sh [tries]`                                                                                                     |
| Streaming (sahte Claude servisi ile)    | Deney sayfası Aşama 6'da gerçek üretim ekranı gelince kaldırıldı; sonuçları PLAN Aşama 3'te                                                     |

## Durum

Aşamaların durumu ve kanıtları [docs/PLAN.md](docs/PLAN.md), kabul senaryolarının durumu
[docs/ACCEPTANCE.md](docs/ACCEPTANCE.md) dosyasındadır. Teslimde yetişmeyen kısımlar, atlanan bonuslar dahil, bu
bölümde listelenecek (Aşama 18).
