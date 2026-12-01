# Smart Campaign Composer

Pazarlamacının doğal dilde yazdığı kampanya brief'ini Claude ile **hedef kitle kuralına** ve **SMS / e-posta
taslaklarına** çeviren bir uygulama. Çıktılar backend'de doğrulanır ve insan onayına sunulur. Onaylanan mesajlar
kuyruk üzerinden mock provider'a gönderilir ve gönderim canlı izlenir. Claude önerir, son kararı insan verir.

> **Durum:** Aşama 0–5 tamamlandı: proje iskeleti, gereksinim belgeleri, atomik kuyruk ve streaming deneyleri,
> alıcı verisi ve seed, kitle kuralı ve sayımı. Kampanya akışı henüz yok. Aşamalar ve kanıtları için [docs/PLAN.md](docs/PLAN.md) dosyasına bakın.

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
| `make test`    | PHPUnit testlerini ayrı PostgreSQL test veritabanında çalıştırır      |
| `make lint`    | Pint, ESLint ve Prettier kontrolü (`make format` düzeltir)            |
| `make analyse` | Larastan (level 8) ve `vue-tsc` tip kontrolü                          |
| `make check`   | Tüm kalite kapıları: lint, analyse ve test                            |
| `make vite`    | Static build yerine HMR'lı Vite dev server (<http://localhost:5173>)  |
| `make restart` | Web sunucusunu ve queue worker'ı yeniden başlatır                     |
| `make shell`   | `app` konteynerinde shell açar                                        |

## Mimari özeti

Mimari kararlar [DECISIONS.md](DECISIONS.md) §1'de. Hedeflenen akış (ayrıntısı [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md) dosyasında):

```
brief ─► Claude: segment kuralı + mesaj taslakları (JSON, stream)
      ─► backend doğrulaması ─► önizleme / düzenleme ─► insan onayı
      ─► kuyruk ─► mock provider ─► canlı takip (dashboard polling)
```

Servisler:

| Servis          | Rol                                                                                                   |
| --------------- | ----------------------------------------------------------------------------------------------------- |
| `app`           | Laravel 13 / PHP 8.4. `/api/*` altındaki JSON API'yi ve Vue SPA'yı **aynı origin'den** sunar          |
| `queue`         | Aynı kod ve imajla çalışan Laravel database queue worker'ı (`php artisan queue:work`)                 |
| `mock-provider` | Henüz yok (Aşama 8). Gerçek bir SMS/e-posta sağlayıcısını taklit eden ayrı HTTP servisi               |
| `db`            | PostgreSQL 18. Uygulama verisi, kuyruk tabloları ve ayrı test veritabanı (`campaign_composer_test`)   |
| `assets`        | Tek seferlik iş: `npm ci` ve `vite build` çalıştırıp çıkar. Laravel `public/build` dizinini sunar     |
| `vite`          | Yalnızca `make vite` ile açılır. HMR'lı geliştirme sunucusu                                           |

### API (şu an)

| Endpoint                   | Ne yapar                                                                                                      |
| -------------------------- | ------------------------------------------------------------------------------------------------------------- |
| `POST /api/audience/count` | Kuralın eşleşen, ulaşılabilir, SMS ve e-posta sayılarını ve demo referans tarihini döndürür. Kural biçimi [DECISIONS.md](DECISIONS.md) §13'te. |

### Dizin yapısı (özet)

```
app/                 Laravel uygulama kodu
resources/js/        Vue 3 + TypeScript SPA (giriş noktası: app.ts)
resources/views/     SPA'nın HTML kabuğu (app.blade.php)
routes/api.php       JSON API
routes/web.php       SPA catch-all rotası (/api ve /up hariç)
docker/              PHP imajı, entrypoint ve PostgreSQL init script'leri
docs/                Gereksinimler, plan ve kabul kriterleri
tests/               PHPUnit testleri (Feature / Unit)
ai-sessions/         Claude oturum export'ları
```

## Test ve kalite

- `make test`, ayrı bir PostgreSQL test veritabanında (`campaign_composer_test`) ve geliştirme veritabanına
  bağlanamayan bir test rolüyle çalışır. Gerçek Claude API'ye çıkmaz.
- Mock LLM ile çalışan testler Aşama 6'da, uçtan uca Playwright akışı Aşama 8'de eklenecek.

## Deneyler

Mimarinin iki varsayımı, üzerine özellik yazılmadan önce denendi. Sonuçlar [docs/PLAN.md](docs/PLAN.md) Aşama 2 ve
3'te.

| Deney                                   | Nasıl çalıştırılır                                                                                                                              |
| --------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| Atomik kuyruk                           | `make test` (`QueueAtomicityTest`)                                                                                                              |
| Worker çökmesi (SIGKILL)                | `tests/Experiments/worker-crash.sh [tries]`                                                                                                     |
| Streaming (sahte Claude servisi ile)    | `docker compose --profile experiments up -d fake-anthropic`, ardından <http://localhost:8000/experiments/stream>                                |
| Streaming, tarayıcıda ölçüm             | `node tests/Experiments/stream-browser-check.mjs <normal\|drop\|cancel\|server-restart>` (makinede Node 24 ve Google Chrome gerekir)        |

## Durum

Aşamaların durumu ve kanıtları [docs/PLAN.md](docs/PLAN.md), kabul senaryolarının durumu
[docs/ACCEPTANCE.md](docs/ACCEPTANCE.md) dosyasındadır. Teslimde yetişmeyen kısımlar, atlanan bonuslar dahil, bu
bölümde listelenecek (Aşama 18).
