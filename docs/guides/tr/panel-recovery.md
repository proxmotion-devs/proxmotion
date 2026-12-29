# Paneli kurtarma

[English](../panel-recovery.md)

Bu rehber bir yükseltme başarısız olduğunda ya da sorun çıkardığında, bir konteyner veya birim kaybolduğunda ve panel yeni bir sunucuya taşınacağında ne yapılacağını anlatır. Her adım panelin web arayüzü kapalıyken de çalışır. Arkasındaki kararlar [ADR 0070](../../adr/0070-recovery.md) içindedir. Yedeklerin kendisi [Panel yedekleri](panel-backups.md) rehberinde anlatılır. İkisi ayrıldığında İngilizce metin geçerlidir.

> **Tek kullanımlık kurulumlarda doğrulandı** (2026-12-22, 1.0.8 betaları): geri alma ve geri yükleme, panel kapalıyken ve yarıda kesilen bir çalışmadan sonra da, Debian 13 üzerinde native bir kurulumda ve bir Compose projesinde; eski sunucunun anahtarlarıyla yeni kurulmuş native bir sunucuya taşıma. Henüz üretimdeki bir sunucuda denenmedi.

Kurtarma her zaman kurulumun iki anahtarını ister: `APP_KEY` ve `PROXMOTION_BACKUP_KEY`. İkisinin de bir kopyasını sunucunun dışında saklayın (bkz. [Panel yedekleri §2](panel-backups.md#2-iki-anahtar)).

## 1. Bir yükseltmeyi geri almak

`proxmotion rollback`, yükseltmeden önceki veritabanıyla birlikte önceki bir sürüme döner. **O yedekten sonra panelde yapılan her değişiklik kaybolur**: oluşturulan sunucular, görevler, ayarlar. Proxmox'ta hiçbir şey değişmez; o arada oluşturulan sunucular yerinde kalır ve bir sonraki eşitlemeden sonra sapma olarak görünür. Komut neyi geri yükleyeceğini söyler ve bir şey değiştirmeden önce sorar (`--yes` soruyu atlar).

Native:

```bash
sudo proxmotion rollback              # /opt/proxmotion/releases altında tutulan en yeni eski sürüme
sudo proxmotion rollback --to 1.0.6   # tutulan belirli bir sürüme
```

Compose, proje dizininden (Compose eski sürüm tutmaz, bu yüzden `--to` gerekir):

```bash
proxmotion rollback --compose --to 1.0.6
```

Kurulu `proxmotion` komutu olmayan bir Compose sunucusunda geçerli sürümün kurulum betiğini aynı şekilde çalıştırın: `bash install.sh rollback --compose --to 1.0.6`.

Komut:

1. yükseltme kilidini alır ve hedefin veritabanının yedeğini bulur. İlk tercih, `proxmotion:upgrade` komutunun migration'lardan önce aldığı en yeni `pre_update` panel yedeğidir (manifesti içerdiği şemayı `schema_version` olarak kaydeder). Native bir sunucuda böyle bir yedek yoksa native yükseltmenin aldığı `mariadb-dump`'a, `/opt/proxmotion/backups/before-<hedef>-to-*.sql` dosyasına döner. İkisi de yoksa durur ve hiçbir şeyi değiştirmez. Hedeften yapılan son yükseltmeden eski bir panel yedeği kullanılmaz: ikisinin arasında yapılan değişiklikler kaybolurdu;
2. paneli bakım moduna alır (native) ya da konteynerlerini durdurur (Compose);
3. kodu değiştirir: `current` tutulan sürümü gösterir ve onun nginx, PHP-FPM ve systemd şablonları yazılır (native), ya da `.env` içindeki `PROXMOTION_VERSION` hedefi gösterir ve imajları çekilir (Compose);
4. veritabanını hedefin kendi koduyla geri yükler (`panel-backups:restore`), ya da dökümü yeniden oluşturulan `proxmotion` veritabanına yetkileriyle birlikte yükler;
5. servisleri başlatır, `/up` adresini denetler ve paneli yeniden açar.

Kod değiştikten sonra bu adımlardan biri başarısız olursa panel kapalı kalır ve hedef sürüm artık kurulu sürümdür. Hatanın söylediği nedeni giderip aynı komutu yeniden çalıştırın: geri almayı aynı yedekle tamamlar (`/opt/proxmotion/rollback.pending`, Compose projesinde `.proxmotion-rollback.pending`). Eklerseniz `--keep-database` burada da geçerlidir. Tamamlanan bir yükseltme bu kaydı siler. Bu arada paneli kendiniz açtıysanız (`artisan up` ya da `docker compose up -d`) sonraki geri alma da kaydı siler ve devam etmez: o yedeği geri yüklemek, sonradan yapılan değişiklikleri silerdi.

Migration'lar hiçbir zaman `migrate:rollback` ile geri alınmaz: birçoğu silinen veriyi geri getiremez, yedeği geri yüklemek ise tam sonuç verir.

`--keep-database` yalnızca kodu değiştirir ve veritabanını olduğu gibi bırakır. Bunu yalnızca migration çalıştırmayan bir yükseltmeden sonra kullanın; *Güncellemeler* sayfasındaki yükseltme geçmişi her yükseltmenin kaç migration çalıştırdığını gösterir.

## 2. Bir yedeği sunucudan geri yüklemek

`proxmotion restore`, panel kapalıyken bir panel yedeğini geri yükler; örneğin yeni bir sunucuda ya da kaybolan bir birimden sonra:

```bash
sudo proxmotion restore /root/proxmotion-20270110T023000Z-<uuid>.pmxbackup
proxmotion restore --compose ./proxmotion-20270110T023000Z-<uuid>.pmxbackup
```

Native kurulumda arşiv, panelin kullanıcısı olarak yedek dizinine (`storage/app/private/panel-backups`) kopyalanır. Compose'da tek seferlik bir `migrate` konteynerine salt okunur bağlanır. Geri yüklemenin kendisi `panel-backups:restore` komutudur ([Panel yedekleri §6](panel-backups.md#6-geri-yükleme)): veritabanı şeması kurulu sürümden farklı olan bir arşivi reddeder ve önce kurulması gereken sürümü söyler.

## 3. Durumlar

| Durum | Ne yapılır |
| --- | --- |
| Bir yükseltme başarısız oldu ve panel bakım modunda kaldı | Yükseltmenin yazdığı hatayı okuyun. Nedeni giderip `proxmotion upgrade` komutunu yeniden çalıştırın: bekleyen hedefle devam eder. Başarısız olmaya devam ederse `proxmotion rollback` çalıştırın. |
| Yükseltme yarıda kesildi (elektrik kesintisi, kapanan oturum) | `proxmotion upgrade` komutunu yeniden çalıştırın: kesilen çalışmayı beklemez ve onun aldığı yedeği korur. Yarıda kalan bir migration *already exists* hatası verebilir. O zaman o yedeği geri yükleyen `proxmotion rollback` komutunu çalıştırıp yeniden yükseltin. |
| 1.1.0-rc.1 ya da daha eskisinden geri dönüş *The archive does not match its manifest* hatasıyla duruyor | Yedekte, önceki bir geri dönüşten kalan ve eski sürümün tanımadığı sistem simgeleri var. Ondan önceki `pre_update` yedeğini `sudo proxmotion restore <arşiv>` ile geri yükleyin (o yedekten sonraki değişiklikler kaybolur), sonra `sudo proxmotion upgrade` çalıştırın. 1.1.0-rc.2 ve sonrasına yükseltmeler bu simgeleri yedeğe almaz. |
| Bir yükseltme bitti ama yeni sürüm sorun çıkarıyor | `proxmotion rollback`. Yükseltmeden sonraki değişiklikler kaybolur. |
| Bir Compose konteyneri kayboldu ya da bozuldu | `docker compose up -d`. Konteynerler durum tutmaz. |
| Compose `storage` birimi kayboldu | Yerel yedekler, yüklenen marka görselleri ve tema paketleri gider. En yeni uzak kopyayı `docker compose run --rm migrate php artisan panel-backups:fetch s3 <dosya>` (ya da `sftp`) ile getirip geri yükleyin. Uzak kopya yoksa marka görsellerini ve tema paketlerini yeniden yükleyin. |
| Compose `mariadb` birimi kayboldu | `docker compose up -d` boş bir veritabanı oluşturur. En yeni yerel yedeği `proxmotion restore --compose` ile geri yükleyin. |
| Native sunucu kayboldu ya da panel yeni bir sunucuya taşınıyor | Arşivin sürümünü yeni sunucuya kurun (`install.sh --version X.Y.Z`), `APP_KEY` ve `PROXMOTION_BACKUP_KEY` değerlerini `/opt/proxmotion/shared/.env` dosyasına geri koyun, arşivi kopyalayıp `sudo proxmotion restore <arşiv>` çalıştırın, sonra her zamanki gibi yükseltin. |
| `APP_KEY` kayboldu | Veriler geri yüklenir (`--allow-different-app-key`), ama şifreli sütunlar okunamaz: küme tokenlarını, DNS sağlayıcısı bilgilerini ve webhook gizli anahtarlarını yeniden girin. Saklanan root parolaları ve uygulama çıktıları gider. Hiçbir şey bir anahtarı yeniden üretmez ya da tahmin etmez. |
| `PROXMOTION_BACKUP_KEY` kayboldu | Mevcut arşivler açılamaz. Yeni bir anahtar belirleyin (`php artisan panel-backups:key`) ve hemen yeni bir yedek alın. |
| Panel *This panel cannot be opened from your address* yanıtını veriyor | Adresiniz *Panel ayarları → Güvenlik → Panele erişim* listesinde yok. Sunucuda `cd /opt/proxmotion/current/panel && sudo -u proxmotion php artisan panel:networks --allow=<adresiniz>` (Compose: `docker compose exec web php artisan panel:networks --allow=<adresiniz>`) ya da paneli herkese açmak için `--clear` çalıştırın. Mesajdaki adres proxy'nizin adresiyse `TRUSTED_PROXIES` değerini ayarlayın. |
