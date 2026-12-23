# Telegram ve Discord bildirimleri

> Bu, [İngilizce kılavuzun](../chat-notifications.md) çevirisidir. Farklılık olursa İngilizcesi geçerlidir.

Panel, olaylarını ve yöneticilerin yaptıklarını bir Telegram sohbetine ve bir Discord kanalına
yazabilir ([ADR 0082](../../adr/0082-telegram-and-discord.md)). Bunu yalnızca Sahipler kurar:
*Panel ayarları → Bildirimler → Telegram ve Discord*.

Sohbetteki herkes, panelde neyi görebildiğine bakılmadan oraya gönderilen her şeyi okur. İletilerde
sunucu ve yönetici adları ile hata metinleri bulunur; parola ya da anahtar hiçbir zaman bulunmaz.
İletileri Telegram ya da Discord saklar.

## Telegram

1. Telegram'da **@BotFather**'a yazın, `/newbot` gönderin ve yönergeleri izleyin. Botun anahtarını
   yanıtında verir.
2. Bir grup oluşturun ya da var olanı açın ve botu ekleyin. Kanalda botun yönetici olması gerekir.
3. Grupta `/` ile başlayan bir ileti gönderin, örneğin `/start`.
4. Tarayıcınızda `https://api.telegram.org/bot<anahtar>/getUpdates` adresini açın. `"chat":{"id":`
   ifadesinden sonraki sayı sohbet numarasıdır. Grupların numarası `-` ile başlar.
5. Konuları olan bir grupta aynı yanıttaki `message_thread_id` konu numarasıdır.
6. Panelde anahtarı ve sohbet numarasını girin, olayları seçin ve kaydedin.

## Discord

1. Kanalın ayarlarını açın, ardından *Entegrasyonlar → Webhook'lar → Yeni Webhook*.
2. *Webhook URL'sini Kopyala* deyin, panele girin, olayları seçin ve kaydedin.

Bu adresi bilen herkes kanala yazabilir. Adres dışarı sızarsa webhook'u Discord'da silin.

## Ne gönderilir

- **Olaylar:** e-postayla gidenlerin aynısı, her biri bir kez. *E-posta bildirimleri gönder* kapalıyken
  de gönderilir. Yinelenenler, bildirimleri yineleme süresini bekler.
- **Etkinlik kaydı:** kapalı ya da yeni kayıtlar dakikada bir toplanarak. *Girişler, erişim, ayarlar ve
  panelin kendisi* seçeneği sunucular üzerindeki işleri dışarıda bırakır. En çok 15 kayıt yazılır,
  kalanı sayı olarak eklenir.

*Deneme iletisi gönder* hizmetin yanıtını gösterir. İletiler gelmiyorsa *Hatalar* sayfasında son yanıtı
içeren bir kayıt vardır:

| Yanıt | Anlamı |
|---|---|
| `HTTP 401` | Bot anahtarı yanlış ya da iptal edilmiş |
| `HTTP 400 … chat not found` | Sohbet numarası yanlış ya da bot sohbette değil |
| `HTTP 403` | Bot çıkarılmış ya da oraya yazamıyor |
| `HTTP 404` | Discord: webhook silinmiş |
| *Hizmete ulaşılamadı* | Panelin sunucusu oraya HTTPS bağlantısı açamıyor |
