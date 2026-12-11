# AI oturum kayıtları

Şartname, case boyunca Claude ile yapılan **tüm** çalışma oturumlarının export'larının bu dizine eklenmesini
ister ([REQUIREMENTS.md](../docs/REQUIREMENTS.md), R-30). Kayıtlar ne kadar AI kullanıldığına göre puanlanmaz.
Amaç, problemin nasıl ele alındığının ve AI çıktısının nasıl doğrulandığının görülmesidir.

Bu dosyalar geçmiş konuşmaların kayıtlarıdır. İçlerindeki "onay bekliyor", "sonra konuşacağız" veya
"henüz yapılmadı" ifadeleri konuşmanın o andaki durumunu anlatır; bugünün açık iş listesi değildir.
Güncel uygulama durumu [README'de](../README.md), kararlar [DECISIONS'ta](../DECISIONS.md), tarihli test
kanıtları [PLAN'dadır](../docs/PLAN.md). Konuşmalar kişisel bilgi temizliği dışında değiştirilmez.

## Nasıl eklenir

- **Claude Code:** Oturumu `/export` komutuyla dışa aktarın ve bu dizine sıra numaralı bir adla kaydedin
  (ör. `02-veri-modeli-ve-seed.txt`). Kapsadığı aşamaları aşağıdaki tabloya ekleyin.
- **claude.ai:** Paylaşım linklerini `links.md` dosyasına, kısa bir açıklamayla ekleyin.
- **Hiçbir export'ta olmayan bir aralık:** Bilgisayardaki gerçek yerel oturum kaydından (Claude Code'un JSONL
  dosyası) çıkarılabilir. Dosyanın başında "yerel oturum kaydından çıkarıldı, /export değildir" yazar ve dosya
  aşağıdaki gibi temizlenir. Kaydı olmayan bir konuşma sonradan yazılıp eklenmez.

`/export`, Claude Code'un yerleşik komutudur; yeni bir model yanıtı gerektirmez. Eski bir oturumun kaydı
duruyorsa yeniden açılıp bu komutla dışa aktarılabilir. Aşağıdaki 11–14 dosyaları bu şekilde alındı.

## Kayıtlar

| Dosya                                    | Kapsadığı aşamalar ([PLAN.md](../docs/PLAN.md))                                                     |
| ---------------------------------------- | --------------------------------------------------------------------------------------------------- |
| `01-kurulum-ve-altyapi-deneyleri.txt`    | Aşama 0–3: proje iskeleti, gereksinim/plan/kabul belgeleri, atomik kuyruk ve worker çökmesi deneyi, streaming deneyi |
| `02-gonderim-ikinci-tur-dogrulama.txt`   | Aşama 8, 10, 11 ikinci tur, oturumun son özetten sonraki kısmı: kararların belgelenmesi, yük deneyi 5–7, eski ekran koduyla onay testi, son `make check` ve `make e2e` |
| `03-ucuncu-tur-ve-gercek-claude.txt`     | 02 ile aynı oturumun devamı (ilk 1.215 satırı 02 ile aynı). Aşama 8, 10, 11 üçüncü tur: test ortamı korumaları, 429 ve veritabanı hatası, belirsiz onay cevabı. Aşama 9: gerçek Claude entegrasyonu, iki süre sınırı, deneme betiği, uydurma anahtarla gerçek API denemesi, sayfadan ayrılınca üretimin iptali |
| `04-izleme-arayuz-ve-ci.txt`             | 03 ile aynı oturumun devamı (ilk 11.252 satırı 03 ile aynı). Aşama 9: gerçek anahtarla tek deneme ve kapanış. Aşama 12 ve 13: metrics, health, provider karşılaştırması, arayüz; kullanıcının denemesinden sonra health süre sınırı, liste çağrısındaki 429 ve bozuk provider listesi düzeltmeleri. Aşama 14: GitHub Actions CI, yeşil ve bilerek kırmızı koşular |
| `05-veri-kitle-uretim-onay-yerel-kayit.txt` | **Yerel oturum kaydından çıkarıldı, /export değildir** (2026-12-05). Sırada 01 ile 02 arasındadır: 1 Aralık 15:09 – 2 Aralık 13:59 (UTC). Aşama 4–7 (veri modeli ve seed, kitle hesabı, sahte Claude ile üretim, kayıt, düzenleme ve onay) ile Aşama 8, 10 ve 11'in ilk turu. Kullanıcı mesajları ve Claude'un yazdıkları tam; araç çıktıları kısaltılmış, düşünme blokları yok |
| `06-zamanlama-ab-dil-ve-teslim-provasi.txt` | 04 ile aynı oturumun devamı (ilk 3.514 satırı 04'ün son kısmının tekrarı). Aşama 14'ün kapanışı. Aşama 15: planlı gönderim, onay cevabı beklenirken ekrandan ayrılma. Aşama 16: A/B varyantları, yeni arayüz, sayfalı kampanya listesi. Aşama 17: alıcının dilinde içerik. Aşama 18: hız sınırı tavanı, temiz kurulum provası, Codex incelemesindeki hatanın düzeltilmesi, birleşik yük deneyi, 05'in çıkarılması |
| `07-canli-claude-degerlendirmesi-yerel-kayit.txt` | **Yerel oturum kaydından çıkarıldı, /export değildir** (2026-12-05). 06 ile aynı oturumun 06'nın `/export`'undan sonraki kısmı (5 Aralık 10:19 UTC'den itibaren). Aşama 18'in sonu: 06'nın yerine konması, canlı Claude değerlendirmesi (ücretsiz prova, 1 $ sınırlı gerçek koşu), belgeler, son kontroller, `bb74cf0`'ın commit'i, push'u ve CI'ı; ardından bütçe hesabının düzeltilmesi (önce anahtarsız test). Son commit, push ve CI bu dosya çıkarıldıktan sonra yapıldı |
| `08-canli-degerlendirme-ve-butce-duzeltmesi.txt` | 06 ve 07 ile aynı oturumun kullanıcının `/export`'u (2026-12-06; ilk 22.419 satırı 06'nın tekrarı). Sonrası 07'nin kapsadığı kısım; 07'de olmayan son commit (`3ad6e01`), push ve CI dahil |
| `09-gercek-claude-hazirligi-yerel-kayit.txt` | **Yerel oturum kaydından çıkarıldı, /export değildir** (2026-12-06). 08 ile aynı oturumun 08'in `/export`'undan sonraki kısmı (6 Aralık 10:46 – 12:43 UTC): 08'in yerine konması, `ba0e7f6`'nın commit'i, push'u ve CI'ı; ücretli API ile deneme için geliştirme yığınının hazırlanması (Docker ağı Wi-Fi ağıyla çakışıyordu; anahtar token harcamayan Models API ile doğrulandı); Aşama 19 isteği |
| `10-cakisma-kutusu-arayuz-readme-ve-demo-hatalari.txt` | Aynı oturumun kullanıcının `/export`'u (2026-12-06). Bağlam özetlendikten sonrasıyla, 09'un bittiği andan başlar. Aşama 19: çakışma kutusu hatası (önce kırmızı test), arayüz cilası, README'nin case metnine göre yeniden yazılması, demoda varsayılan provider hataları; `510c967` ve `ede6890`'ın commit'i, push'u ve CI'ı |
| [11-01-veri-kitle-uretim-onay-export.txt](11-01-veri-kitle-uretim-onay-export.txt) | 05'in `/export` karşılığı, bölüm 1/6. 1 Aralık 20:54 UTC'deki bağlam özetlemesinden hemen önceki kayıt; 01 ile de örtüşen kısımlar var |
| [11-02-veri-kitle-uretim-onay-export.txt](11-02-veri-kitle-uretim-onay-export.txt) | 05'in `/export` karşılığı, bölüm 2/6. 1 Aralık 22:15 UTC'deki özetlemeden önceki kayıt |
| [11-03-veri-kitle-uretim-onay-export.txt](11-03-veri-kitle-uretim-onay-export.txt) | 05'in `/export` karşılığı, bölüm 3/6. 2 Aralık 11:01 UTC'deki özetlemeden önceki kayıt |
| [11-04-veri-kitle-uretim-onay-export.txt](11-04-veri-kitle-uretim-onay-export.txt) | 05'in `/export` karşılığı, bölüm 4/6. 2 Aralık 12:02 UTC'deki özetlemeden önceki kayıt |
| [11-05-veri-kitle-uretim-onay-export.txt](11-05-veri-kitle-uretim-onay-export.txt) | 05'in `/export` karşılığı, bölüm 5/6. 2 Aralık 13:31 UTC'deki özetlemeden önceki kayıt |
| [11-06-veri-kitle-uretim-onay-export.txt](11-06-veri-kitle-uretim-onay-export.txt) | 05'in `/export` karşılığı, bölüm 6/6. 2 Aralık 14:03 UTC'deki özetlemeden önceki kayıt; 02 ile de örtüşen kısımlar var |
| [12-gercek-claude-hazirligi-export.txt](12-gercek-claude-hazirligi-export.txt) | 09'un `/export` karşılığı. 6 Aralık 12:49 UTC'deki özetlemeden önceki kayıt; 08'in ardından gelen arşivleme, gerçek API denemesi hazırlığı ve Aşama 19 isteği |
| [13-arsiv-ve-teslim-kapanisi-export.txt](13-arsiv-ve-teslim-kapanisi-export.txt) | 10'un devamını da içeren `/export`. 6 Aralık 14:59 UTC'deki özetlemeden önceki kayıt; 10 ile örtüşür ve ardından gelen export'u taşıma ile commit/push isteğini içerir |
| [14-son-oturum-kapanisi-export.txt](14-son-oturum-kapanisi-export.txt) | Son özetlemeden sonraki `/export`. 6 Aralık'taki son belge, commit/push ve CI durum kontrolleri; yerel oturumun sonuna kadar |

**Önceki kapsam kontrolü (4–6 Aralık 2026).** 05, 07 ve 09'daki bölümler önce gerçek yerel kayıttan çıkarıldı.
07'nin kapsadığı bölüm daha sonra kullanıcının `/export` çıktısına da girdi (08). 05 ve 09'un `/export`
karşılıkları ile 10'un ardından gelen kapanış kısmı eksikti.

**Eksik export'ların tamamlanması (2026-12-11).** Kaynak JSONL'nin ilgili özetlemelerden önceki kısmı,
satır eklenmeden veya değiştirilmeden ayrı dosyalara kopyalandı. Bu kopyalar salt okunur bağlanarak Claude Code
2.1.337'de `--resume` ve `--fork-session` ile açıldı; çıktıları programın kendi `/export` komutu oluşturdu.
14 için son kayıt doğrudan açıldı. Orijinal kaydın SHA-256 özeti işlem öncesi ve sonrasında aynı kaldı.
İşlem internet erişimi kapalı ayrı bir ortamda yapıldı; model çağrısı ve ücret oluşmadı.

05 aralığındaki 12, 09 aralığındaki 3 ve kapanıştaki 4 kullanıcı mesajının tam metni, kişisel bilgi temizliği
ve terminalin satır/biçim farkları hesaba katılarak yeni çıktılarda doğrulandı. Yerleşik komutlar bu mesaj
sayısına dahil değildir. Böylece 05 ve 09'un `/export` biçimindeki eksikliği kapandı; 10'dan sonraki kapanış da
13–14'e eklendi. Dosya numaraları eklenme sırasıdır; konuşmaların tarih sırası değildir.

11–14 dosyaları yeniden yazılmış konuşmalar değildir. Yalnız kişisel bilgiler temizlendi; mesajların ve araç
çıktılarının gösterimi Claude Code'un `/export` biçimidir. Önceki 05, 07 ve 09 dökümleri karşılaştırma için
korundu; bunların "yerel kayıttan çıkarıldı" etiketleri değiştirilmedi.

## Eklemeden önce temizleyin

- API key'ler ve token'lar
- `.env` dosyalarının içeriği
- Kişisel bilgiler: e-posta adresleri, telefon numaraları, gerçek isimler
- Kullanıcı adı içeren yerel dosya yolları (ör. `/home/<kullanıcı>/…`)

Hızlı kontrol:

```bash
grep -rnE 'sk-ant-[A-Za-z0-9_-]+|ANTHROPIC_API_KEY=.+' ai-sessions/
grep -rnoE '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}' ai-sessions/ | sort -u
grep -rnoE '/home/[^/ ]+' ai-sessions/ | sort -u
```

İkinci ve üçüncü komutlar yalnızca gözden geçirilecek adayları listeler. Örnek alan adları ya da araçların kendi
adresleri gibi zararsız eşleşmeler olabilir.
