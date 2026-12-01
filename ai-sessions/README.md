# AI oturum kayıtları

Projede kullanılan Claude oturumlarının export'ları bu dizinde tutulur. Bu dizin teslim şartlarından biridir.

- **Claude Code:** Oturumu `/export` ile dışa aktarın ve buraya `NN-konu.md` adıyla kaydedin
  (ör. `01-proje-iskeleti.md`).
- **claude.ai:** Paylaşım linklerini `links.md` dosyasına ekleyin.

Eklemeden önce şunları temizleyin: API key'ler, `.env` içerikleri, e-posta/telefon gibi kişisel bilgiler ve
yerel dosya yolları. Hızlı bir kontrol için:

```bash
grep -rnE 'sk-ant-[A-Za-z0-9_-]+|ANTHROPIC_API_KEY=.+' ai-sessions/
```
