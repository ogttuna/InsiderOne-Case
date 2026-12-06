# AI oturum kayıtları

Şartname, case boyunca Claude ile yapılan **tüm** çalışma oturumlarının export'larının bu dizine eklenmesini
ister ([REQUIREMENTS.md](../docs/REQUIREMENTS.md), R-30). Kayıtlar ne kadar AI kullanıldığına göre puanlanmaz.
Amaç, problemin nasıl ele alındığının ve AI çıktısının nasıl doğrulandığının görülmesidir.

## Nasıl eklenir

- **Claude Code:** Oturumu `/export` komutuyla dışa aktarın ve bu dizine sıra numaralı bir adla kaydedin
  (ör. `02-veri-modeli-ve-seed.txt`). Kapsadığı aşamaları aşağıdaki tabloya ekleyin.
- **claude.ai:** Paylaşım linklerini `links.md` dosyasına, kısa bir açıklamayla ekleyin.
- **Hiçbir export'ta olmayan bir aralık:** Bilgisayardaki gerçek yerel oturum kaydından (Claude Code'un JSONL
  dosyası) çıkarılabilir. Dosyanın başında "yerel oturum kaydından çıkarıldı, /export değildir" yazar ve dosya
  aşağıdaki gibi temizlenir. Kaydı olmayan bir konuşma sonradan yazılıp eklenmez.

Claude export'u kendisi alamaz. Bu yüzden her aşamanın sonunda ve bir oturum kapanırken kullanıcıya `/export`
komutunu hatırlatır ([CLAUDE.md](../CLAUDE.md), [PLAN.md](../docs/PLAN.md) çalışma kuralı 4).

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

**Kapsam kontrolü (2026-12-04, 2026-12-05, 2026-12-06).** Claude Code'un yerel oturum kaydındaki her kullanıcı mesajı
export'larda arandı. 1 Aralık 18:09 ile 2 Aralık 16:59 (TSİ) arası hiçbir export'ta yoktu; bu aralık 05'e yerel
kayıttan çıkarıldı. Aşama 15–18 06'dadır. 06'nın `/export`'undan sonraki kısım (06'yı taşıma isteği, canlı değerlendirme ve bütçe
düzeltmesi) önce 07'ye yerel kayıttan çıkarıldı, sonra kullanıcının `/export`'uyla da alındı (08). Aşama 19'un
`/export`'u (10) bağlam özetlendikten sonrasıyla başlıyor; 08 ile arasındaki kısım 09'a yerel kayıttan çıkarıldı.
Kayıttaki her kullanıcı mesajı bir dosyada var; yalnızca 10'u taşıma isteği export'tan sonra geldi.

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
