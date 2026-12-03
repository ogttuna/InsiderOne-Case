# AI oturum kayıtları

Şartname, case boyunca Claude ile yapılan **tüm** çalışma oturumlarının export'larının bu dizine eklenmesini
ister ([REQUIREMENTS.md](../docs/REQUIREMENTS.md), R-30). Kayıtlar ne kadar AI kullanıldığına göre puanlanmaz.
Amaç, problemin nasıl ele alındığının ve AI çıktısının nasıl doğrulandığının görülmesidir.

## Nasıl eklenir

- **Claude Code:** Oturumu `/export` komutuyla dışa aktarın ve bu dizine sıra numaralı bir adla kaydedin
  (ör. `02-veri-modeli-ve-seed.txt`). Kapsadığı aşamaları aşağıdaki tabloya ekleyin.
- **claude.ai:** Paylaşım linklerini `links.md` dosyasına, kısa bir açıklamayla ekleyin.

Claude export'u kendisi alamaz. Bu yüzden her aşamanın sonunda ve bir oturum kapanırken kullanıcıya `/export`
komutunu hatırlatır ([CLAUDE.md](../CLAUDE.md), [PLAN.md](../docs/PLAN.md) çalışma kuralı 4).

## Kayıtlar

| Dosya                                    | Kapsadığı aşamalar ([PLAN.md](../docs/PLAN.md))                                                     |
| ---------------------------------------- | --------------------------------------------------------------------------------------------------- |
| `01-kurulum-ve-altyapi-deneyleri.txt`    | Aşama 0–3: proje iskeleti, gereksinim/plan/kabul belgeleri, atomik kuyruk ve worker çökmesi deneyi, streaming deneyi |
| `02-gonderim-ikinci-tur-dogrulama.txt`   | Aşama 8, 10, 11 ikinci tur, oturumun son özetten sonraki kısmı: kararların belgelenmesi, yük deneyi 5–7, eski ekran koduyla onay testi, son `make check` ve `make e2e` |
| `03-ucuncu-tur-ve-gercek-claude.txt`     | 02 ile aynı oturumun devamı (ilk 1.215 satırı 02 ile aynı). Aşama 8, 10, 11 üçüncü tur: test ortamı korumaları, 429 ve veritabanı hatası, belirsiz onay cevabı. Aşama 9: gerçek Claude entegrasyonu, iki süre sınırı, deneme betiği, uydurma anahtarla gerçek API denemesi, sayfadan ayrılınca üretimin iptali |
| `04-izleme-arayuz-ve-ci.txt`             | 03 ile aynı oturumun devamı (ilk 11.252 satırı 03 ile aynı). Aşama 9: gerçek anahtarla tek deneme ve kapanış. Aşama 12 ve 13: metrics, health, provider karşılaştırması, arayüz; kullanıcının denemesinden sonra health süre sınırı, liste çağrısındaki 429 ve bozuk provider listesi düzeltmeleri. Aşama 14: GitHub Actions CI, yeşil ve bilerek kırmızı koşular |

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
