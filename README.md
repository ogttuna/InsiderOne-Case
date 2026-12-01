# Smart Campaign Composer

Pazarlamacının doğal dilde yazdığı kampanya brief'ini Claude ile **hedef kitle kuralına** ve **SMS / e-posta
taslaklarına** çeviren bir uygulama. Çıktılar backend'de doğrulanır ve insan onayına sunulur. Onaylanan mesajlar
kuyruk üzerinden mock provider'a gönderilir, gönderim de canlı izlenir. Claude önerir, son kararı insan verir.

> **Durum:** Proje iskeleti hazır. Kampanya akışı adım adım ekleniyor. Tamamlanan ve bekleyen işler
> [Durum](#durum) bölümünde.

## Hızlı başlangıç

Gereksinim: Docker Engine 25+ ve Docker Compose v2. Makinede PHP ya da Node kurulu olması gerekmez.

```bash
cp .env.example .env    # isteğe bağlı: ANTHROPIC_API_KEY değerini girin
docker compose up       # ya da arka planda: make up
```

Uygulama <http://localhost:8000> adresinde açılır. İlk açılışta şunlar otomatik yapılır: Composer bağımlılıkları,
`npm ci` ve Vite build, `.env` ile `APP_KEY` oluşturma, veritabanı migration'ları.

> Linux'ta konteynerler varsayılan olarak UID/GID `1000` ile çalışır. Kullanıcınızın UID'i farklıysa `make up`
> kullanın (UID'inizi kendisi geçirir) ya da `HOST_UID` / `HOST_GID` ortam değişkenlerini export edin.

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

```
brief ─► Claude: segment kuralı + mesaj taslakları (JSON, stream)
      ─► backend doğrulaması ─► insan onayı ─► kuyruk ─► mock provider
      ─► durum takibi (dashboard polling)
```

| Servis   | Rol                                                                                                   |
| -------- | ----------------------------------------------------------------------------------------------------- |
| `app`    | Laravel 13 / PHP 8.4. `/api/*` altındaki JSON API'yi ve Vue SPA'yı **aynı origin'den** sunar          |
| `queue`  | Laravel database queue worker'ı (`php artisan queue:work`)                                            |
| `db`     | PostgreSQL 18. Uygulama verisi, kuyruk tabloları ve ayrı test veritabanı (`campaign_composer_test`)   |
| `assets` | Tek seferlik iş: `npm ci` ve `vite build` çalıştırıp çıkar. Laravel `public/build` dizinini sunar     |
| `vite`   | Yalnızca `make vite` ile açılır. HMR'lı geliştirme sunucusu                                           |

- **Backend:** Controller'lar ince tutulur. Doğrulama FormRequest'lerle, JSON çıktısı API Resource'larla yapılır;
  iş mantığı ayrı sınıflarda durur. Claude çıktısı güvenilmeyen girdi kabul edilir: yapılandırılmış JSON olarak
  alınır, backend'de doğrulanır ve asla SQL olarak çalıştırılmaz.
- **Frontend:** Vue 3, TypeScript ve Tailwind 4 kullanılır. Durum yönetimi component state ve composable'larla
  yapılır. HTTP için native `fetch` kullanılır, AI içeriği de bununla stream olarak okunur.
- **Claude:** Resmî `anthropic-ai/sdk` paketi kullanılır. Model `ANTHROPIC_MODEL` ile seçilir (varsayılan
  `claude-opus-5-5`). Testler gerçek API'ye hiç çıkmaz.

Kararlar ve gerekçeleri [DECISIONS.md](DECISIONS.md) dosyasında.

### Dizin yapısı (özet)

```
app/                 Laravel uygulama kodu
resources/js/        Vue 3 + TypeScript SPA (giriş noktası: app.ts)
resources/views/     SPA'nın HTML kabuğu (app.blade.php)
routes/api.php       JSON API
routes/web.php       SPA catch-all rotası (/api ve /up hariç)
docker/              PHP imajı, entrypoint ve PostgreSQL init script'leri
tests/               PHPUnit testleri (Feature / Unit)
ai-sessions/         Claude oturum export'ları
```

## Test ve kalite

- `make test` testleri PostgreSQL'deki `campaign_composer_test` veritabanında çalıştırır. Bu ayar `phpunit.xml`
  içinde zorlanır, yani geliştirme verisine dokunulmaz.
- Testlerde `ANTHROPIC_API_KEY` boş olmaya zorlanır. LLM çağrıları testlerde mock'lanır.
- Statik analiz: Larastan level 8 ve `vue-tsc`. Stil: Pint (Laravel preset), ESLint ve Prettier.

## Durum

- [x] Proje iskeleti: Docker Compose, Makefile, PostgreSQL, database queue, Vue 3 + TS ve Anthropic SDK
- [ ] Sahte kullanıcı seed'i (birkaç bin kullanıcı, kanal izinleri)
- [ ] Claude entegrasyonu: segment kuralı ve içerik üretimi, stream, JSON doğrulama, mock LLM
- [ ] Önizleme, düzenleme ve insan onayı akışı
- [ ] Kuyrukla gönderim: kanal başına 100 msg/sn limiti, retry ve tekrar gönderim koruması
- [ ] Mock SMS/e-posta provider'ı (hata, gecikme ve 429 simülasyonu)
- [ ] Canlı gönderim dashboard'u ve metrics endpoint'i
