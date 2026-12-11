# Gereksinimler

Bu belge Smart Campaign Composer case şartnamesini kendi cümlelerimizle, eksiksiz ve izlenebilir biçimde aktarır.
Kaynak metin Insider One'ın case şartnamesidir ([bağlantı](https://claude.ai/artifact/Vdtq1yNTx4buTo9A1jTvmj)).
Bu belge ile kaynak arasında fark çıkarsa kaynak geçerlidir.

## Belgedeki bilgi türleri

Belgedeki her bilgi aşağıdaki dört türden birine aittir ve bunlar birbirine karıştırılmaz.

| Tür              | Kimlik    | Anlamı                                                                                                        |
| ---------------- | --------- | ------------------------------------------------------------------------------------------------------------- |
| Şartname maddesi | `R-01`…   | Kaynak metinde açıkça yazan şart. Bu belge şartnameye madde eklemez, yalnızca aktarır.                        |
| Belirsizlik      | `U-01`…   | Şartnamenin açık bıraktığı, yorumlanması gereken nokta. Zorunluluk değildir.                                  |
| Verilmiş karar   | `T-01`…   | Verilmiş teknoloji ya da mimari kararı. Gerekçesi [DECISIONS.md](../DECISIONS.md) dosyasındadır.              |
| Tasarım konusu  | `Ö-01`…   | Geliştirmede ele alınan öneri veya soru. Güncel karar ve DECISIONS bağlantısı §11'de kayıtlıdır.             |

Aynı kimlikler [PLAN.md](PLAN.md) ve [ACCEPTANCE.md](ACCEPTANCE.md) belgelerinde de kullanılır.

## 1. Ürün

**Amaç.** Pazarlamacının doğal dille yazdığı bir kampanya isteğini Claude ile hedef kitleye ve SMS / e-posta
mesajlarına çeviren bir sistem. Sistem sonucu onaya sunar, onaylanınca gönderir ve gönderim durumunu canlı
gösterir.

**Hedef kullanıcı.** Kampanya hazırlayan pazarlamacı. Şartnamenin iş bağlamına göre bu kişiler, her gün
milyonlarca kişiye SMS ve e-posta gönderen Insider One müşterileridir. Bu case'te mesajların alıcıları sahte
kullanıcılardır.

**Çözdüğü problem.** Bir kampanya hazırlamak üç ayrı iş gerektirir: kitleyi tanımlamak, her kanal için metin
yazmak ve karakter limitlerine uymak. Bu araçta pazarlamacı yalnızca ne istediğini yazar. Kitleyi ve metinleri
Claude önerir, son kararı insan verir.

**Odak.** Şartnameye göre case'in en önemli kısmı AI tarafıdır. Claude'u çağırmak yetmez, çıktısının güvenilir
hale getirilmesi beklenir.

> "Milyonlarca kişi" ifadesi yalnızca iş bağlamını anlatır, bu case için bir ölçek hedefi değildir. Şartnamedeki
> veri ölçeği birkaç bin sahte kullanıcıdır (R-22).

## 2. Kullanıcı akışı

```mermaid
flowchart LR
    A[Brief] --> B[Kitle<br/>segment kuralı + kişi sayısı]
    B --> C[İçerik<br/>SMS ve e-posta, stream]
    C --> D[Önizleme<br/>ve düzenleme]
    D --> E[İnsan onayı]
    E --> F[Kuyruk<br/>mock provider'a gönderim]
    F --> G[Canlı takip]
```

| Adım                      | Şartnamedeki tanım                                                                     | Maddeler    |
| ------------------------- | -------------------------------------------------------------------------------------- | ----------- |
| 1. Brief                  | Pazarlamacı ne istediğini doğal dille yazar.                                           | —           |
| 2. Kitle                  | Claude brief'ten bir segment kuralı üretir; arayüz kaç kişiye gideceğini gösterir.     | R-01 – R-04 |
| 3. İçerik                 | SMS ve e-posta içeriği ekrana stream edilerek akar.                                    | R-05 – R-07 |
| 4. Önizleme ve düzenleme  | Pazarlamacı önizler, gerekirse düzenler.                                               | R-08        |
| 5. İnsan onayı            | Pazarlamacı onaylar; son kararı insan verir.                                           | R-08        |
| 6. Gönderim               | Mesajlar kuyruk üzerinden mock provider'a gönderilir.                                  | R-09 – R-12 |
| 7. Canlı takip            | Dashboard gönderim durumunu gösterir.                                                  | R-13 – R-16 |

Şartname akışı beş adımda anlatır: kitle, mesajlar, onay, gönderim ve canlı takip. Burada brief'i ve önizlemeyi
ayrı adım olarak gösterdik; içerik aynıdır.

**Örnek brief (şartnameden):** _"Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara
%30 indirim hatırlatması gönder. Samimi ama kısa olsun."_

## 3. Fonksiyonel gereksinimler

### Kitle

| Madde | Şart                                                                                                     | Kaynaktaki yeri               |
| ----- | -------------------------------------------------------------------------------------------------------- | ----------------------------- |
| R-01  | Claude, brief'ten bir segment kuralı üretir.                                                             | Kullanıcı akışı, adım 1       |
| R-02  | Arayüz, kampanyanın kaç kişiye gideceğini gösterir.                                                      | Kullanıcı akışı, adım 1       |
| R-03  | Claude'un ürettiği segment kuralı backend'de doğrulanır. LLM çıktısı doğrudan SQL olarak çalıştırılmaz.  | Fonksiyonel gereksinimler     |
| R-04  | İzni olmayan kullanıcıya o kanaldan mesaj gönderilmez.                                                   | Fonksiyonel gereksinimler     |

### İçerik

| Madde | Şart                                                                                          | Kaynaktaki yeri           |
| ----- | --------------------------------------------------------------------------------------------- | ------------------------- |
| R-05  | SMS ve e-posta içeriği üretilir ve ekrana stream edilerek akar.                               | Kullanıcı akışı, adım 2   |
| R-06  | İçerik kanal limitlerine uyar: SMS en fazla 160 karakter, e-posta konusu en fazla 80 karakter.| Fonksiyonel gereksinimler |
| R-07  | `{{first_name}}` gibi kişiselleştirme değişkenleri desteklenir.                               | Fonksiyonel gereksinimler |

### Onay

| Madde | Şart                                                                                             | Kaynaktaki yeri                       |
| ----- | ------------------------------------------------------------------------------------------------ | ------------------------------------- |
| R-08  | Pazarlamacı içeriği önizler, gerekirse düzenler ve onaylar. Claude önerir, son kararı insan verir.| Kullanıcı akışı, adım 3; iş bağlamı   |

### Gönderim

| Madde | Şart                                                              | Kaynaktaki yeri                                    |
| ----- | ----------------------------------------------------------------- | -------------------------------------------------- |
| R-09  | Mesajlar asenkron bir kuyruk üzerinden mock provider'a gönderilir.| Kullanıcı akışı, adım 4; fonksiyonel gereksinimler |
| R-10  | Kanal başına saniyede en fazla 100 mesaj gönderilir.              | Fonksiyonel gereksinimler                          |
| R-11  | Aynı kişiye aynı mesaj iki kez gitmez.                            | Fonksiyonel gereksinimler                          |
| R-12  | Retry stratejisini aday tasarlar.                                 | Fonksiyonel gereksinimler                          |

### Takip

| Madde | Şart                                              | Kaynaktaki yeri                                                                  |
| ----- | ------------------------------------------------- | -------------------------------------------------------------------------------- |
| R-13  | Dashboard gönderim durumunu canlı gösterir.       | Kullanıcı akışı, adım 5                                                          |
| R-14  | Canlı gönderim durumu için bir endpoint bulunur.  | "Canlı gönderim durumu, metrics ve health check endpoint'leri." (bkz. U-05)     |
| R-15  | Metrics endpoint'i bulunur.                       | Aynı cümle                                                                       |
| R-16  | Health check endpoint'i bulunur.                  | Aynı cümle                                                                       |

### Gerçek dünyaya etki

| Madde | Şart                                                                                                                                  | Kaynaktaki yeri |
| ----- | ------------------------------------------------------------------------------------------------------------------------------------- | --------------- |
| R-17  | Gerçek kimseye mesaj gitmez. Alıcılar adayın oluşturduğu sahte kullanıcılardır, gönderim de adayın yazdığı mock provider'a yapılır.   | Kullanıcı akışı |

## 4. AI gereksinimleri

Şartname bu bölümü "case'in en önemli kısmı" olarak tanımlar.

| Madde | Şart                                                                    |
| ----- | ----------------------------------------------------------------------- |
| R-18  | Claude'un çıktısı yapılandırılmış (JSON) olur.                          |
| R-19  | Claude'un çıktısı backend'de kontrol edilir.                            |
| R-20  | Testler gerçek API key olmadan, mock bir LLM ile çalışır.               |

Şartname ayrıca geliştirme sırasında mock bir LLM ile çalışmaya izin verir. Gerçek modelle denemek için Claude
Console'dan alınan kendi API key'imiz kullanılabilir. Bunlar zorunluluk değil, izindir.

## 5. Kaynaklar (adayın hazırlayacakları)

| Madde | Şart                                                                                                                                                                                                 |
| ----- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| R-21  | Uygulama Claude API key'ini `.env` dosyasındaki `ANTHROPIC_API_KEY` değişkeninden okur. Repoda bir `.env.example` bulunur.                                                                          |
| R-22  | Birkaç bin kullanıcılık sahte kullanıcı seed'i hazırlanır. Hangi alanların gerektiğine aday karar verir. Şartname örnek olarak ad, e-posta, telefon, şehir, alışveriş geçmişi ve kanal izinlerini sayar. |
| R-23  | Gerçek bir servisi taklit eden basit bir mock SMS / e-posta provider'ı yazılır. Retry ve rate limit mantığını gerçekten sınayabilmek için zaman zaman hata, gecikme ve 429 döndürür.                 |

## 6. Teknoloji şartı

| Madde | Şart                                                                                                   |
| ----- | ------------------------------------------------------------------------------------------------------ |
| R-24  | Frontend Vue.js, backend Go ya da PHP, LLM Claude API. Veritabanı, kuyruk ve kütüphaneler adayın seçimidir. |

Bizim seçimlerimiz §10'dadır.

## 7. Teslim, AI kullanımı ve değerlendirme

### Teslim edilecekler

| Madde | Şart                                                                                                                                                                                              |
| ----- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| R-25  | GitHub ya da GitLab repository.                                                                                                                                                                   |
| R-26  | `docker compose up` ile tek komutla kurulum. Seed verisi ve mock provider da buna dahildir.                                                                                                      |
| R-27  | `make test` ile çalışan testler.                                                                                                                                                                  |
| R-28  | `README.md`: kurulum ve kısa mimari özeti.                                                                                                                                                        |
| R-29  | `DECISIONS.md`: önemli kararlar ve nedenleri.                                                                                                                                                     |
| R-30  | `ai-sessions/`: case boyunca Claude ile yapılan **tüm** çalışma oturumlarının export'ları (Claude Code'da `/export`, claude.ai'da paylaşım linki). Göndermeden önce API key ve kişisel bilgiler temizlenir. |

### Kapsam ve süre

| Madde | Şart                                                                                                                         |
| ----- | ---------------------------------------------------------------------------------------------------------------------------- |
| R-31  | Her şeyi yapmak yerine çekirdek akışın sağlam olması tercih edilir. Yetişmeyen kısımları README'de belirtmek yeterlidir.     |
| R-32  | Teslim süresi 7 gündür.                                                                                                      |

### AI araçlarının kullanımı ve belgelenmesi

- Claude Code, Cursor gibi araçların kullanımı serbesttir, hatta beklenir. Önemli olan üretilen kodu anlamak ve
  sahiplenmektir.
- Oturum kayıtları ne kadar AI kullanıldığına göre puanlanmaz. Kayıtlardan görülmek istenen, problemin nasıl ele
  alındığı ve AI çıktısının nasıl doğrulandığıdır.
- Bu şartı nasıl karşıladığımız [ai-sessions/README.md](../ai-sessions/README.md) ve [PLAN.md](PLAN.md)
  (çalışma kuralları) dosyalarında anlatılır.

### Değerlendirme ölçütleri

| Ölçüt                  | Ağırlık |
| ---------------------- | ------- |
| LLM entegrasyonu       | %25     |
| Mimari ve kararlar     | %20     |
| Backend güvenilirliği  | %20     |
| Frontend               | %20     |
| Test ve kod kalitesi   | %15     |

### Bonus (isteğe bağlı, zorunlu değil)

| Kimlik | Konu                              |
| ------ | --------------------------------- |
| B-1    | Zamanlanmış gönderim              |
| B-2    | A/B varyantları                   |
| B-3    | Kullanıcının diline göre içerik   |
| B-4    | CI pipeline                       |

Şartnamede dördü de isteğe bağlıdır; bu belge onları zorunluluğa çevirmez. Onlarla ilgili planımız
[PLAN.md](PLAN.md) dosyasının F bölümündedir.

### Sonraki adım

Proje olumlu bulunursa 30 dakikalık bir review görüşmesi yapılır ve çözüm ile kararlar birlikte konuşulur. Soru ya
da ek süre ihtiyacı için Insider One'a yazılabilir.

## 8. Limitler ve güvenilirlik beklentileri (özet)

Bu tablo yeni bir şart eklemez. Yukarıdaki maddeleri tek yerde toplar.

| Konu                  | Şartnamedeki beklenti                                                 | Maddeler         |
| --------------------- | --------------------------------------------------------------------- | ---------------- |
| SMS uzunluğu          | En fazla 160 karakter                                                 | R-06             |
| E-posta konusu        | En fazla 80 karakter                                                  | R-06             |
| Gönderim hızı         | Kanal başına saniyede en fazla 100 mesaj (üst sınır, hedef değil)     | R-10             |
| Tekrar gönderim       | Aynı kişiye aynı mesaj en fazla bir kez                               | R-11             |
| İzin                  | İzin verilmeyen kanaldan gönderim yapılmaz                            | R-04             |
| LLM çıktısı           | Yapılandırılmış JSON; backend'de kontrol; SQL olarak çalıştırılmaz    | R-03, R-18, R-19 |
| Dış servis hataları   | Provider hata, gecikme ve 429 döndürür; retry stratejisi tasarlanır   | R-12, R-23       |
| İşleme biçimi         | Gönderim asenkron kuyrukla yapılır                                    | R-09             |
| Test bağımsızlığı     | Testler gerçek key olmadan, mock LLM ile çalışır                      | R-20             |
| Gerçek dünyaya etki   | Gerçek kişiye mesaj gitmez                                            | R-17             |
| Gizlilik              | Export'larda API key ve kişisel bilgi bulunmaz                        | R-30             |

Şartname bunların dışında sayısal bir hedef koymaz (yanıt süresi, erişilebilirlik oranı, toplam throughput gibi).
"Backend güvenilirliği" değerlendirmede %20 ağırlığa sahiptir.

## 9. Belirsizlikler

Bu tablo şartnamenin açık bıraktığı noktaları kaydeder; uygulamada karar bekleyen işler listesi değildir.
Her birinin uygulamadaki karşılığı bir teknoloji seçimi (T) veya §11'deki tasarım kararıdır (Ö).

| Kimlik | Şartnamenin açık bıraktığı nokta                                                                                                                                                          | İlgili madde       |
| ------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------ |
| U-01   | Veri modeli, ekran listesi ve endpoint tasarımı verilmemiştir.                                                                                                                            | T-10, Ö-01, Ö-08, Ö-25 |
| U-02   | "160 karakter"in nasıl sayılacağı belirtilmemiştir: Türkçe karakterler, SMS kodlaması (GSM-7 / UCS-2), değişkenlerin yerleştirilmeden önce mi sonra mı sayılacağı.                         | Ö-05               |
| U-03   | "Aynı mesaj"ın tanımı yoktur. Aynı kampanya, kanal ve kişi üçlüsü mü kastediliyor, aynı metin mi? Bir kampanya yeniden gönderilirse ne olacağı da belirsizdir.                              | Ö-09, Ö-11         |
| U-04   | Opt-out mekanizması ayrıntılandırılmamıştır. Şartnamede yalnızca "izni olmayan kullanıcıya o kanaldan mesaj gönderilmez" ifadesi vardır. İznin onay ile gönderim arasında değişmesi tanımlı değildir. | Ö-14               |
| U-05   | "Canlı"nın ne sıklıkta güncellemek olduğu, "canlı gönderim durumu"nun ayrı bir endpoint olup olmadığı, metrics'in içeriği ve health check'in kapsamı belirtilmemiştir.                      | T-07, Ö-16, Ö-17   |
| U-06   | Retry ayrıntıları (deneme sayısı, bekleme süresi, geçici ve kalıcı hata ayrımı) adaya bırakılmıştır.                                                                                       | Ö-12               |
| U-07   | Hız sınırının kapsamı belirsizdir: kanal başına tüm kampanyaların toplamı mı, kampanya başına mı?                                                                                         | Ö-13               |
| U-08   | Mock provider'ın biçimi ("basit bir servis"), hata oranları ve ayrı bir süreç olup olmadığı belirtilmemiştir.                                                                              | T-14, Ö-15         |
| U-09   | Kimlik doğrulama ve çok kullanıcılı kullanım anılmamıştır.                                                                                                                                | Ö-18               |
| U-10   | E-posta gövdesi için bir limit ya da format belirtilmemiştir; şartname yalnızca konu için limit koyar.                                                                                    | Ö-05               |
| U-11   | Segment kuralının hangi kriterleri desteklemesi gerektiği belirtilmemiştir. Örnek brief şehir, son 30 günde sepete ekleme ve alışveriş yapmama kriterlerini kullanır.                      | Ö-01, Ö-25         |
| U-12   | Brief belirsizse ya da karşılanamayan bir kriter içeriyorsa sistemin nasıl davranacağı tanımlı değildir.                                                                                   | Ö-07               |
| U-13   | Arayüzün ve üretilen içeriğin dili belirtilmemiştir. "Kullanıcının diline göre içerik" ayrıca bir bonus maddedir (B-3).                                                                     | Ö-27               |
| U-14   | Mock LLM'in yalnızca testlerde mi yoksa geliştirme ve demo sırasında da mı kullanılacağı belirtilmemiştir. Planımızda uçtan uca akış önce mock LLM ile kurulur (PLAN Aşama 6–8). | Ö-23, Ö-24         |
| U-15   | 7 günlük teslim süresinin başlangıç tarihi belirtilmemiştir.                                                                                                                              | Kullanıcı teyidi   |

## 10. Teknoloji ve mimari seçimlerimiz

Verilmiş kararların dizini. Kimin karar verdiği, gerekçesi ve durumu ("uygulandı, doğrulandı" ya da "seçildi,
doğrulanacak") [DECISIONS.md](../DECISIONS.md) dosyasının ilgili bölümündedir.

| Kimlik | Karar                                                                                                                         | DECISIONS |
| ------ | ----------------------------------------------------------------------------------------------------------------------------- | --------- |
| T-01   | Backend: PHP 8.4 ve Laravel 13                                                                                                | §1        |
| T-02   | Frontend: Vue 3 + TypeScript (Vite, Tailwind 4); SPA, API ile aynı origin'den sunulur                                         | §1        |
| T-03   | Veritabanı: PostgreSQL 18                                                                                                     | §2        |
| T-04   | Kuyruk: Laravel database queue                                                                                                | §3        |
| T-05   | LLM erişimi: resmî Anthropic PHP SDK; mod `ANTHROPIC_MODE` (varsayılan mock), model `ANTHROPIC_MODEL` (varsayılan `claude-sonnet-5-5`) | §8, §20   |
| T-06   | AI içeriği gerçekten stream edilir; protokol NDJSON                                                                           | §5        |
| T-07   | Canlı takip: 1–2 sn polling, terminal durumda durur                                                                           | §5        |
| T-08   | HTTP istemcisi: native `fetch`                                                                                                | §4        |
| T-09   | Bağımlılıklar somut ihtiyaçla eklenir; başlangıçta component state ve composable'lar                                          | §4        |
| T-10   | Kampanya işlemleri için açık JSON endpoint'leri; Laravel'in standart doğrulama araçları                                       | §10       |
| T-11   | Çalışma ortamı: Docker Compose ve Makefile; `artisan serve`, 4 worker                                                         | §6        |
| T-12   | Testler: PHPUnit, ayrı PostgreSQL test veritabanı ve rolü, gerçek Claude API'ye çıkış yok; yanlış veritabanına yönlendiren eski ayarlarda migration, seed, worker ve testler başlamadan durur | §7        |
| T-13   | Kod kalitesi: Pint, Larastan (level 8), vue-tsc, ESLint, Prettier                                                             | §9        |
| T-14   | Web ve worker aynı kodu kullanan ayrı süreçler; mock provider ayrı bir HTTP servisi; ince controller'lar, gereksiz katman yok | §1        |
| T-15   | Kuyruk işleri tekrar çalışabilir; engellenen, aynı mesajın ikinci kez gönderilmesidir                                         | §3        |
| T-16   | Uçtan uca tarayıcı testi: Playwright, izole ortamda; geliştirme verisine dokunmaz                                              | §7        |
| T-17   | Deneylerde yerel sahte Claude servisi; yanıt resmî SDK'dan geçer                                                              | §5        |
| T-18   | Alıcı verisi: `recipients` (izinler kolon, `locale` varsayılanı tr) ve `recipient_events`; 3.330 mock alıcı (3.000 Türkçe; Aşama 17'de 300 İngilizce ve 30 dili boş ya da desteklenmeyen eklendi) | §12, §26  |
| T-19   | Seed yalnızca eksikleri ekler; demo referans tarihi saklanır, kitle pencereleri ona göre                                      | §12       |
| T-20   | Kitle kuralı: beyaz listeli koşullar, hepsi sağlanmalı; geçersiz ya da boş kural reddedilir; parametreli sorgular             | §13       |
| T-21   | Desteklenmeyen istek: koşullar değiştirilmez, anlaşılır hata verilir; soru-cevap akışı yok                                    | §14       |
| T-22   | İçerik üretimi: SDK üzerinden brief’in şehir/gün/etkinlik ve teklif kalıplarına tepki veren sahte Claude servisi (mock); tanınmayan koşul atlanmaz; segment ve içerik ayrı çağrı; iki aşamada ortak en fazla iki düzeltme; 3 değişken, limitler değerler yerleşince | §15       |
| T-23   | Frontend testleri: Vitest                                                                                                     | §15       |
| T-24   | Kampanya kaydı ve onay: taslak kaydedilir; kural ve metin düzenlemeleri birlikte yeni revizyon; kişi/kanal özeti gösteren ayrı onay penceresi; onay son kaydedilmiş revizyona ve incelenen kitle haline (kişiler, kanallar, adresler, mesaj değerleri) verilir, kitle değiştiyse fark gösterilip yeniden inceleme istenir; onaylanan kitle kişi kişi saklanır; yarım, geçersiz, kaydedilmemiş ya da ulaşılabilir alıcısız taslak onaylanmaz; sekmeler birbirini ezmez | §16       |
| T-25   | Erişim: uygulama yalnızca localhost'tan; başka bir site kayıt ya da onay başlatamaz; giriş yok                                 | §16       |
| T-26   | Gönderim: onay, mesaj kayıtları ve kuyruk işleri tek transaction; onaylanan metin ve kitle korunur; izin/adres claim UPDATE'inde ve kısa kilitli transaction'da kontrol edilir, HTTP transaction dışındadır, yeni alıcı yok; ekranda kabul edilen metin gönderimde değişmeden gider; cevabı belirsiz onayda (cevapsız, 5xx, yarım gövde) ekran kampanyayı yeniden sorar ve sonuç belirsizken kesin başarı ya da başarısızlık göstermez; mock provider kabul ettiğini kalıcı saklar, bir anahtarı bir kez kabul eder; eski kampanyalar gönderilmez; takip ekranı kaldığı yerden sürer, geç yanıt ekranı geri almaz | §17       |
| T-27   | Yeniden deneme: geçici hatada sınırlı deneme; doğrudan gönderimin kaydedilen 429'u ayrı sayılır, 6 gönderim denemelik bütçeyi ve hata beklemesini tüketmez. 429'da istenen süre kısaltılmadan tüm kanal bekler (durum sorgusunda da); sorgunun 429'u önceki yanıtsız gönderimi bütçeden çıkarmaz. Boş 2xx kabul sayılmaz, bir mesaja aynı anda tek çağrı; yanıt kaybında kabul sorgulanır, sonuç bilinmiyorsa mesaj başarısız gösterilmez. Sonuç yazılamazsa iş veritabanı düzelene kadar kuyrukta kalır; 60 dakikalık süre sınırı korunur | §18       |
| T-28   | Hız sınırı: kanal başına saniyede en çok 100 çağrı; tüm kampanyalar, worker'lar ve yeniden denemeler aynı sınırı paylaşır; 429 gelince sırasını almış bekleyen worker da çağırmaz | §19       |
| T-29   | Zamanlanmış gönderim: onayda hemen ya da 1 dk – 30 gün ileri bir zaman, kullanıcının saatiyle ve saat dilimi görünür; sunucuda UTC; saatinden önce çağrı yok, plan veritabanında; 60 dk süre planlanan saatte başlar; saati gelmeden iptal edilebilir | §24       |
| T-30   | A/B varyantları: B'yi üretimde Claude yazar; iki varyant birlikte düzenlenir, kontrol edilir ve onaylanır; onayda kitle kişi bazında deterministik olarak yarıya bölünür (fark en çok 1 kişi), kişi iki kanalda aynı varyantı alır, varyant mesaja yazılır ve değişmez; sonuçlar varyant bazında teslim sonuçları | §25       |
| T-31   | Dil: Türkçe ve İngilizce; Claude her içeriği iki dilde yazar; alıcının dili `locale`'in ana dilinden, boş ya da desteklenmeyen dil Türkçe; önizleme kişinin alacağı dili gösterir; dil kitle sürümündedir, onayda mesaja yazılır ve değişmez; A/B ve zamanlama korunur | §26       |

## 11. Tasarım konuları ve kararları

Geliştirme sırasında açılan tasarım konularının tümü karara bağlandı. Aşağıdaki satırlar güncel kararı,
ilgili aşamayı ve DECISIONS bölümünü gösterir. `Ö-xx` kimlikleri eski plan ve test bağlantıları korunacak
şekilde kullanılmaya devam eder.

| Kimlik | Konu                                   | Güncel karar ve kaydı                                                                                                                                                                             | Karar aşaması |
| ------ | -------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------- |
| Ö-01   | Segment kuralı formatı                 | **Karara bağlandı (Aşama 5):** beyaz listeli koşullar (şehir; son N günde olay oldu / olmadı), hepsi sağlanmalı; geçersiz ya da boş kural reddedilir (DECISIONS §13).                              | 5             |
| Ö-02   | Claude çağrısının yapısı               | **Karara bağlandı (Aşama 6, 9):** segment ve içerik iki ayrı çağrı; önce kural doğrulanıp kitle gösterilir, sonra içerik üretilir (DECISIONS §15). İki çağrıda da yapılandırılmış çıktı (JSON şeması) istenir; backend doğrulaması kalır (DECISIONS §20). | 6, 9          |
| Ö-03   | Stream protokolü ve iptal              | **Karara bağlandı (Aşama 3):** NDJSON; iptalde sunucu üretimi bırakıyor (DECISIONS §5).                                                                                                         | 3             |
| Ö-04   | Hatalı ya da yarım AI çıktısı          | **Feedback sonrası güncellendi (2026-12-10):** tamamlanmış geçersiz yanıt için doğrulama hataları modele geri verilir; kitle ve içerik toplam en fazla iki düzeltme hakkını paylaşır. Son geçerli çıktı kaydedilir; haklar biterse hata gösterilir. Belirsiz/desteklenmeyen istek, ret ve yarım yanıt düzeltilmez (DECISIONS §15). Her model çağrısı ilk deneme dahil en fazla 2 kez, yalnızca akış başlamadan ve istenen bekleme süre bütçesine sığarsa çalışır; sığmazsa anlaşılır hata (DECISIONS §20). | 6, 9          |
| Ö-05   | Karakter limitlerinin ölçümü           | **Karara bağlandı (Aşama 6):** görünen karakter (grapheme) sayılır; limitler değerler yerleşince her alıcı için kontrol edilir; son kontrol backend'de. **10 Aralık feedback eki:** GSM-7 / UCS-2 tahmini parça sayısı ayrıca gösterilir; 160/80 sınırı değişmez (DECISIONS §15). | 6             |
| Ö-06   | Kişiselleştirme değişkenleri           | **Karara bağlandı (Aşama 6, 7):** `first_name`, `last_name`, `city`; bilinmeyen değişken reddedilir; boş değerde yedek metin yok, eksik alan ve kişi sayısı gösterilir (DECISIONS §15). Önizleme kitleden seçilen bir alıcının verisiyle, sunucuda yapılır (§16). | 6, 7          |
| Ö-07   | Belirsiz ya da karşılanamayan brief    | **Karara bağlandı (Aşama 6, 9):** desteklenmeyen ya da belirsiz (kitle, teklif) bir kısım varsa kriter uydurulmaz, koşullar değiştirilmez; eksik olan gösterilir, kitle ve taslak üretilmez, kullanıcı brief'i düzenler. Yalnızca üslup eksikse nötr dil kullanılır. Soru-cevap akışı yok (DECISIONS §14, §20). | 6, 9          |
| Ö-08   | Kampanya, revizyon ve onay kuralları   | **Karara bağlandı (Aşama 7; 2026-12-10 kullanıcı onaylı geri bildirim):** taslak kaydedilir; kural ve metinler düzenlenebilir, birlikte yeni revizyon olur; onay önce kişi/kanal özeti gösteren pencere açar; onay revizyon numarasıyla ve yalnızca en son kaydedilmiş revizyona verilir; eski revizyon ya da ikinci onay 409; onaydan sonra düzenleme yok; ulaşılabilir alıcısı olmayan kampanya onaylanmaz; yarıda kalan üretim kaydedilmez (DECISIONS §16, T-24). | 7 |
| Ö-09   | Alıcı listesinin sabitlenmesi          | **Karara bağlandı (Aşama 7, kullanıcı):** onaylanan kitle onay anında kişi kişi saklanır, gönderim ona bağlanır; onay incelenen kitle haline verilir (DECISIONS §16, T-24). Gönderim anında izin kontrolü Ö-14. | 7             |
| Ö-10   | Gönderim birimi                        | **Karara bağlandı (Aşama 8, Claude):** mesaj başına bir kayıt ve bir kuyruk işi; durumlar `queued`, `sending`, `retrying`, `sent`, `failed`, `skipped`, `unknown`; sonuçlanan mesaj değişmez; 4 worker, `--timeout=20`, `retry_after` 30 sn; feedback sonrası normal kapanış için `stop_grace_period: 30s` (DECISIONS §17, T-26). | 8             |
| Ö-11   | Çift gönderim koruması                 | **Karara bağlandı (Aşama 8, kullanıcı + Claude):** `(kampanya, kişi, kanal)` benzersiz; her mesajın kendi idempotency anahtarı her çağrıda gider; mock provider kabul ettiği mesajı kalıcı saklar ve aynı anahtarı ikinci kez kabul etmez, yeniden başlasa bile (DECISIONS §17, T-26). | 8, 10         |
| Ö-12   | Retry stratejisi                       | **Karara bağlandı (Aşama 10, kullanıcı + Claude):** geçici hatada (5xx, 408, yanıtsızlık) sınırlı ve jitter'lı üstel bekleme, en çok 6 sayılan gönderim denemesi; **10 Aralık geri bildirimi:** doğrudan gönderimin kaydedilen 429'u ayrı sayaçta, bu bütçeden ve hata beklemesinden hariç; 429'da `Retry-After` kısaltılmadan tüm kanal bekler, durum sorgusunda da; kimliksiz 2xx kabul sayılmaz; bir mesaja aynı anda tek çağrı; 4xx kalıcıdır; yanıt kaybında anahtarla durum sorgulanır, sonuç öğrenilemezse mesaj "sonuç bilinmiyor" olur ve ekranda gösterilir; iş kendiliğinden vazgeçmez, mesaj sonuçlanana kadar kuyrukta kalır, 60 dakikalık süre sınırı mesajda tutulur (DECISIONS §18, T-27). | 10        |
| Ö-13   | Hız sınırı uygulaması                  | **Karara bağlandı (Aşama 11, kullanıcı + Claude):** sınır kanal başına, yeniden denemeler ve durum sorguları dahil tüm kampanyalar ve worker'lar için ortak; veritabanında kanal başına tek satırlık çağrı takvimi, çağrılar arası 10,5 ms; 429 kanala bir duraklama bitişi yazar ve beklemedeki slotlar geçersiz olur (DECISIONS §19, T-28). | 11            |
| Ö-14   | İzin kontrolünün zamanı                | **Karara bağlandı (Aşama 8; 10 Aralık geri bildirimi):** izin/adres ve claim aynı kısa transaction'da doğrulanır; uygun olmayan kanal sebebiyle atlanır, önceki belirsiz kabul olasılığı korunur. Claim sonrasındaki iptal başlamış HTTP çağrısını geri alamaz. Onaydan sonra yeni alıcı eklenmez (DECISIONS §17, T-26). | 8             |
| Ö-15   | Mock provider'ın ayrıntıları           | **Karara bağlandı (Aşama 8 ve 10, Claude; kalıcılık kullanıcı):** Node 24 + yerleşik `node:sqlite`, bağımlılıksız; kanal başına endpoint, idempotency anahtarı, anahtarla durum sorgusu, kendi saniyede 100 sınırı; hata modları (429, 503, yavaş yanıt, yanıt kaybı, ret) ortam değişkeni ya da `PUT /_control` ile; kabul edilenler ve tüm çağrılar kalıcı kayıtta, `/v1/messages` ve `/_stats` ile sorgulanır (DECISIONS §17). Geliştirme yığınında küçük oranlarla varsayılan olarak açık, e2e'de kapalı (kullanıcı, Aşama 19). | 8, 10, 19 |
| Ö-16   | Metrics içeriği ve formatı             | **Karara bağlandı (Aşama 12):** JSON, `GET /api/metrics`: kanal ve durum bazında mesajlar, denemeler, provider çağrıları sonuçlarıyla (429 dahil), çağrı hızı, kuyruk, kuyrukta dönen işler, süresi geçmiş ve sonucu bilinmeyen mesajlar, provider kayıtlarıyla karşılaştırma (DECISIONS §21). | 12            |
| Ö-17   | Health check kapsamı                   | **Karara bağlandı (Aşama 12):** canlılık `/up`; hazır olma `GET /api/health`: veritabanı (yoksa 503), kuyruk ve gönderim uyarıları (`degraded`) (DECISIONS §21). | 12            |
| Ö-18   | Kimlik doğrulama                       | **Karara bağlandı (Aşama 7):** uygulama yalnızca localhost'tan erişilir ve başka sitelerden gelen yazma istekleri reddedilir (kullanıcı); bu yüzden giriş eklenmedi (Claude). DECISIONS §16, T-25. | 7             |
| Ö-19   | Web sunucusu                           | **Karara bağlandı (Aşama 3):** şimdilik `artisan serve` (DECISIONS §6).                                                                                                                        | 3             |
| Ö-20   | Vue Router                             | **Karara bağlandı (Aşama 7):** Vue Router eklendi; kampanya sayfasının kendi adresi var (DECISIONS §16). Dashboard adresi Aşama 8'de. | 7 |
| Ö-21   | Model ayarları                         | **Karara bağlandı (Aşama 9):** `effort` `low`, `max_tokens` segmentte 4.000, içerikte 8.000 (DECISIONS §20). Gerçek denemeden sonra (token verisi PLAN Aşama 9'da) sınırlar şimdilik değiştirilmedi (kullanıcı, 2026-12-03). | 9             |
| Ö-22   | Prompt injection önlemleri             | **Karara bağlandı (Aşama 9):** brief prompt'ta etiketler arasında veri olarak ayrılır, içindeki etiketler silinir; asıl güvence çıktı doğrulamasıdır (DECISIONS §20; R-03, R-19). | 9             |
| Ö-23   | API key yokken demo modu               | **Karara bağlandı (Aşama 9):** açık mod ayarı (`ANTHROPIC_MODE`), varsayılan mock; gerçek modda anahtar eksik ya da hatalıysa anlaşılır hata, mock'a dönüş yok; ekranda mod görünür (DECISIONS §20). | 9             |
| Ö-24   | Mock LLM'in bağlandığı katman          | **Karara bağlandı (Aşama 6):** SDK üzerinden konuşulan sahte Claude servisi, normal kuruluma dahil (DECISIONS §15). | 6             |
| Ö-25   | Seed tasarımı                          | **Karara bağlandı (Aşama 4):** `recipients` ve `recipient_events`, izinler kolon, 3.000 mock alıcı, yalnızca eksikleri ekleyen seed, demo referans tarihi (DECISIONS §12).                                                              | 4             |
| Ö-26   | Frontend bileşen testleri              | **Karara bağlandı (Aşama 6):** Vitest eklendi (DECISIONS §15). Uçtan uca tarayıcı testi T-16 ile Playwright. | 6             |
| Ö-27   | Arayüz ve içerik dili                  | **Karara bağlandı:** arayüz Türkçe (Aşama 6, DECISIONS §15); içerik Türkçe ve İngilizce (Aşama 17, Ö-32, DECISIONS §26). Alıcının diline göre seçim uygulanmıştır (B-3). | 6             |
| Ö-28   | Arayüz geri bildirimleri               | **Karara bağlandı (Aşama 7 ve 13):** düzenleme sırasında karakter sayaçları, alan bazında hatalar ve kaydedilmemiş değişiklik uyarısı (DECISIONS §16); polling bağlantı hatası göstergesi ve artan aralıkla yeniden deneme, API ve kural doğrulama hatalarının Türkçe mesajları (DECISIONS §22). | 7, 13         |
| Ö-29   | CI pipeline (B-4)                      | **Karara bağlandı (Aşama 14, kullanıcı):** GitHub Actions'ta her push ve pull request'te `make check` ve `make e2e`, gerçek API anahtarı olmadan (DECISIONS §23). | 14            |
| Ö-30   | Zamanlanmış gönderim (B-1)             | **Karara bağlandı (Aşama 15, kullanıcı):** zaman onayda seçilir (hemen ya da 1 dk – 30 gün ileri), kullanıcının saatiyle ve saat dilimi görünür, UTC saklanır; mesajlar ve gecikmeli işler onayda yazılır; 60 dk süre planlanan saatte başlar; saati gelmeden iptal edilebilir, başladıktan sonra edilemez (DECISIONS §24, T-29). | 15            |
| Ö-31   | A/B varyantları (B-2)                  | **Karara bağlandı (Aşama 16, kullanıcı):** iki varyant; B'yi üretimde Claude yazar; ikisi de düzenlenir, önizlenir ve birlikte onaylanır; kitle kişi bazında yaklaşık yarıya bölünür, kişi iki kanalda aynı varyantı alır ve varyantı değişmez; sonuçlar varyant bazında teslim sonuçlarıdır (DECISIONS §25, T-30). | 16            |
| Ö-32   | Kullanıcının diline göre içerik (B-3)  | **Karara bağlandı (Aşama 17, kullanıcı):** Türkçe ve İngilizce; boş ya da desteklenmeyen dilde Türkçe; önizlemede gidecek dil görünür; onaylanan içerik değişmez; A/B ve zamanlama korunur; Claude her zaman iki dili yazar; demo verisine yeni alıcılar eklenir; bölgeli kodlar ana dile göre sayılır (DECISIONS §26, T-31). | 17            |

## 12. İzlenebilirlik

Her şartname maddesinin ve bonusun hangi aşamada ele alınacağı ve hangi kabul senaryolarıyla doğrulanacağı. Güncel
durumlar [PLAN.md](PLAN.md) ve [ACCEPTANCE.md](ACCEPTANCE.md) dosyalarındadır.

| Madde | Konu                                        | Aşama         | Kabul senaryoları                   |
| ----- | ------------------------------------------- | ------------- | ----------------------------------- |
| R-01  | Segment kuralı üretimi                      | 6, 9          | AK-1, AI-7, AI-8                    |
| R-02  | Kişi sayısının gösterilmesi                 | 5, 6          | AK-1, KT-4, KT-7, KT-9              |
| R-03  | Kural doğrulama, SQL yok                    | 5, 6          | AI-3, AI-4                          |
| R-04  | Kanal izni                                  | 5, 8          | AK-1, KT-1, KT-2, KT-9              |
| R-05  | İçeriğin stream edilmesi                    | 3, 6, 9       | AK-2, AI-9, TK-3                    |
| R-06  | 160 / 80 karakter limiti                    | 6, 7          | AK-4, AI-5, ON-2                    |
| R-07  | Kişiselleştirme değişkenleri                | 6             | AI-6, KT-5                          |
| R-08  | Önizleme, düzenleme, insan onayı            | 7, 8          | AK-3, AK-4, AK-5, AK-8, ON-1, ON-6  |
| R-09  | Asenkron kuyruk, mock provider              | 2, 8          | AK-5, AK-8, GN-1, GN-11, TK-6       |
| R-10  | Kanal başına en fazla 100 mesaj/sn          | 11            | GN-3, GN-5, GN-12                   |
| R-11  | Aynı kişiye aynı mesaj bir kez              | 2, 8, 10      | GN-2, GN-7, GN-9, GN-10, ON-3, TK-2 |
| R-12  | Retry stratejisi                            | 10            | GN-4, GN-8                          |
| R-13  | Canlı dashboard                             | 8, 12         | AK-6, AK-7, TK-1                    |
| R-14  | Canlı gönderim durumu endpoint'i            | 8             | IS-3                                |
| R-15  | Metrics endpoint'i                          | 12            | IS-2                                |
| R-16  | Health check endpoint'i                     | 0, 12         | IS-1, AL-4                          |
| R-17  | Gerçek kişiye mesaj gitmez                  | 4, 8          | IS-9                                |
| R-18  | JSON çıktı                                  | 6, 9          | AI-1                                |
| R-19  | Çıktının backend'de kontrolü                | 6, 9          | AI-1, AI-2, AI-5, AI-9              |
| R-20  | Testler mock LLM ile, key'siz               | 6, 9, 18      | AI-15, IS-6                         |
| R-21  | `ANTHROPIC_API_KEY`, `.env.example`         | 0, 9          | AI-14, IS-7                         |
| R-22  | Sahte kullanıcı seed'i                      | 4             | KT-8, IS-5                          |
| R-23  | Hata, gecikme ve 429 döndüren mock provider | 8, 10         | GN-4, GN-5, GN-6, GN-7              |
| R-24  | Teknoloji şartı                             | 0             | — (T-01, T-02, T-05)                |
| R-25  | Repository                                  | 0             | —                                   |
| R-26  | `docker compose up`                         | 0, 18         | IS-4, AL-6                          |
| R-27  | `make test`                                 | 0, 18         | IS-6, AL-6                          |
| R-28  | README                                      | 18            | IS-8                                |
| R-29  | DECISIONS                                   | Her aşama     | IS-8                                |
| R-30  | ai-sessions                                 | Her aşama, 18 | IS-7                                |
| R-31  | Yetişmeyenlerin README'de yazılması         | 18            | IS-8                                |
| R-32  | 7 günlük süre                               | —             | —                                   |
| B-4   | CI pipeline (bonus)                         | 14            | BN-4                                |
| B-1   | Zamanlanmış gönderim (bonus)                | 15            | BN-1                                |
| B-2   | A/B varyantları (bonus)                     | 16            | BN-2                                |
| B-3   | Kullanıcının diline göre içerik (bonus)     | 17            | BN-3                                |

## Değerlendirme geri bildirimi · 10 Aralık 2026

Kullanıcının ayrıca onayladığı kural editörü, gönderim öncesi ayrı özet penceresi ve özel iptal/ayrılma
pencereleri T-24 / DECISIONS §16'da izlenir. Bunlar özgün şartnameye yeni cümle eklenerek değil, değerlendirme
geri bildirimi olarak kaydedilir. Desteklenen koşulların kapsamı değişmez; OR ve olay sırası eklenmez.
