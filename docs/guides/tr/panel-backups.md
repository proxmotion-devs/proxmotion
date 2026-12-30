# Panel yedekleri

*English: [../panel-backups.md](../panel-backups.md). İki metin farklıysa İngilizcesi geçerlidir.*

Proxmotion kendi durumunu yedekleyebilir: veritabanını, marka görsellerini, yüklenen işletim sistemi simgelerini ve yüklenen tema paketlerini ([ADR 0068](../../adr/0068-panel-backups.md)). Bu yedekler, vzdump'ın Proxmox'ta yazdığı sunucu yedeklerinden ayrıdır ([ADR 0051](../../adr/0051-snapshots-and-backups.md)). Panel yedeğinde VM diski bulunmaz.

## 1. Yedeğin içeriği

Her yedek, yedek dizininde tek bir dosyadır: `proxmotion-<UTC zaman>-<uuid>.pmxbackup`. Varsayılan dizin `storage/app/private/panel-backups`'tır: yerel kurulumda `/opt/proxmotion/shared/storage` altında, Docker Compose'da `storage` biriminde.

- **Veritabanı:** her tablo, birincil anahtar sırasıyla ve tek bir işlem içinde okunarak JSON satırları olarak yazılır. Oturumlar, önbellek, kuyruktaki işler ve migration tablosu alınmaz. Geri yükleme için aynı veritabanı sunucusu ya da sürümü gerekmez.
- **Marka görselleri** ve **tema paketleri**.
- **Bir manifesto:** panel sürümü, veritabanı sürücüsü, çalışmış migration'lar, her dosyanın satır sayısı ve SHA-256'sı, ayrıca `APP_KEY`'in bir parmak izi. Parmak izi anahtarı hiçbir zaman ele vermez.

Arşiv, 1 MiB'lık parçalar hâlinde AES-256-GCM ile şifrelenir. Değiştirilmiş, kısaltılmış ya da yeri değiştirilmiş bir parça yedeğin denetimden geçmemesine yol açar. `.env` yedekte **bulunmaz**: kurulumun anahtarlarını ve parolalarını içerir ve onu kendiniz saklarsınız (bkz. §2).

Türler: `manual` (bir yöneticinin ya da CLI'ın başlattığı), `scheduled` (zamanlanmış), `pre_update` (`proxmotion:upgrade`'in aldığı) ve `pre_restore` (geri yüklemenin yerine koyduğu durum).

## 2. İki anahtar

Bir yedeğin geri yüklenip yüklenemeyeceğine iki anahtar karar verir. **İkisini de panel sunucusunun dışında**, örneğin parola yöneticinizde saklayın:

| Anahtar | Ne işe yarar | O olmadan |
|---|---|---|
| `PROXMOTION_BACKUP_KEY` | Arşivleri şifreler ve şifrelerini çözer | Hiçbir yedek açılamaz |
| `APP_KEY` | Veritabanındaki değerleri şifreler: Proxmox belirteç sırları, root parolaları, uygulama çıktıları, webhook sırları | Geri yüklenen veritabanındaki şifreli değerler okunamaz |

Kurulum betikleri ilk kurulumda rastgele bir `PROXMOTION_BACKUP_KEY` yazar. Daha eski bir kurulumda ya da Docker Compose ile `.env` dosyasına boş bir `PROXMOTION_BACKUP_KEY=` satırı ekleyip şunu çalıştırın:

```bash
php artisan panel-backups:key
```

Komut yalnızca boş bir satırı doldurur ve anahtarı hiçbir zaman yazdırmaz. Docker Compose ile anahtarı bunun yerine `openssl rand -base64 32` ile üretin, başına `base64:` ekleyip `.env` dosyasına yazın. Ardından kapsayıcıları yeniden başlatın.

Bir yedek her zaman alındığı andaki yedek anahtarını kullanır. Anahtarı değiştirirseniz, onunla alınmış yedekleri sakladığınız sürece eski anahtarı da saklayın.

## 3. Zamanlama, saklama ve uzak kopyalar

Bunlar *Panel ayarları → Yedekler* sayfasında ayarlanır:

- **Zamanlama:** yalnızca elle, her gün, her pazartesi ya da her ayın 1'inde, seçtiğiniz saatte. Saat panelin saat dilimindedir. Zamanlayıcı on dakikada bir baktığı için yedek o saatten sonraki on dakika içinde başlar.
- **Tutulan zamanlanmış yedekler:** daha eski zamanlanmış yedekler hem yerelde hem uzak hedeflerde silinir. Elle alınan yedekler siz silene kadar kalır. En yeni üç güncelleme öncesi ve en yeni üç geri yükleme öncesi yedek tutulur.
- **Uzak kopyalar:** S3 uyumlu depolama, SFTP, [Windows veya NAS paylaşımları](backup-exports.md#windows-ve-nas-paylaşımları) ve [Google Drive](backup-exports.md#google-driveı-bağlama). Her yedek önce yerelde tutulur. İşaretli hedeflere ardından bir kopya gönderilir. Henüz ayarlanmamış bir hedef işaretlenemez.

Her hedefi bir Sahip, yanındaki *Ayarla* bağlantısından, parolasını doğruladıktan sonra ayarlar. *Hedefi dene* oraya küçük bir dosya yazar, geri okur ve siler. Parolalar ve anahtarlar şifreli saklanır ve bir daha gösterilmez. Sunucu ya da hesap değişirse yeniden yazılmaları gerekir.

Bir felaketten sonra geri yükleme yaptığınız panel bunların hiçbirini bilmez. Değerleri `APP_KEY` ve yedek anahtarının kopyasıyla birlikte saklayın. `panel-backups:fetch` bunları `.env` dosyasından alır:

```dotenv
PROXMOTION_BACKUP_S3_ENDPOINT=https://s3.example.com
PROXMOTION_BACKUP_S3_REGION=us-east-1
PROXMOTION_BACKUP_S3_BUCKET=panel-backups
PROXMOTION_BACKUP_S3_PREFIX=proxmotion
PROXMOTION_BACKUP_S3_KEY=
PROXMOTION_BACKUP_S3_SECRET=

PROXMOTION_BACKUP_SFTP_HOST=backup.example.com
PROXMOTION_BACKUP_SFTP_USERNAME=
PROXMOTION_BACKUP_SFTP_PRIVATE_KEY=/opt/proxmotion/shared/backup-key
PROXMOTION_BACKUP_SFTP_ROOT=proxmotion
PROXMOTION_BACKUP_SFTP_HOST_FINGERPRINT=
```

SFTP sunucusunun parmak izi zorunludur; böylece kopya, yalnızca sizinmiş gibi davranan bir sunucuya hiçbir zaman gitmez. Panele yalnızca tek bir kovaya ya da dizine yazabilen kimlik bilgileri verin. SFTP klasörü önceden var olmalıdır. Arşivler zaten şifrelidir, ama panelin sunucusu kaybolduğunda geri döneceğiniz yer uzak kopyadır.

### 3.1 E-postayla gönderilen kopyalar

Doğrudan SMTP veya sendmail yapılandırın ve bildirim ayarlarından bir deneme e-postası gönderin. Gönderici `log` ise e-posta gönderilmez. Yedek gönderici tüm iletiyi günlüğe yazabileceğinden panel birden çok göndericiyi birleştiren yapılandırmaları da kullanmaz.

*Panel ayarları → Yedekler* altında **Yedek alıcısı** olarak güvendiğiniz tek bir adres girin. Gönderimi kapatmak için adresi boş bırakın. Adresi veya sınırı değiştirmek için `settings.manage` ve `panel_backups.manage` yetkileri ile yakın zamanda yapılmış parola doğrulaması gerekir. Etkinlik günlüğüne eski ve yeni adres yazılır. Adres değiştiğinde eski adrese gönderilmek üzere kuyrukta bekleyen iletiler iptal edilir. Geri yükleme kayıtlı adresi de geri getirdiğinden bu ayarı tekrar kontrol edin.

Kuyruk, komut satırından alınanlar dahil, elle veya zamanlamayla alınan yedekleri doğrulamadan sonra şifreli `.pmxbackup` dosyası olarak gönderir. Güncelleme ve geri yükleme öncesi kopyalar gönderilmez. Geçerli bir `PROXMOTION_BACKUP_KEY` yoksa hiçbir ileti gönderilmez. §2'deki iki anahtarı da posta kutusundan ayrı tutun. Eki ve yedek anahtarını elinde bulunduran herkes veritabanını okuyabilir.

**En büyük arşiv boyutu (MiB)** için 1 ile 50 arasında bir değer seçin (varsayılan 15). Base64 boyutu yaklaşık üçte bir oranında artırır. İleti başlıkları için de yer bırakın. Daha büyük arşivler için bir kez eksiz bildirim gönderilir. Sağlayıcınız yine de iletiyi reddedebilir. *Panel yedekleri* sayfasından sonucu kontrol edin ve sorunu giderdikten veya sınırı artırdıktan sonra **E-postayla yeniden gönder** seçeneğini kullanın. Bunun için `panel_backups.manage` yetkisi, yakın zamanda yapılmış parola doğrulaması ve doğrulanmış yerel dosya gerekir. Gönderim hatası yedeği etkilemez. İlk başarılı gönderim *Hatalar* sayfasındaki hatayı kapatır.

Geri yüklemek için eki kaydedin, bayt sayısını ve SHA-256 değerini e-postadakilerle karşılaştırın ve dosya yolunu kullanarak §6'daki adımları izleyin. Panelden silinen yedeğin posta kutusundaki kopyası kalır.

## 4. Komutlar

Bütün komutlar `panel/` içinde çalışır. Yerel kurulumda bu `sudo -u proxmotion php /opt/proxmotion/current/panel/artisan …`, Docker Compose ile `docker compose run --rm migrate php artisan …` demektir.

```bash
php artisan panel-backups:create          # şimdi yedek al
php artisan panel-backups:list            # en yeni yedekler: tür, boyut ve durum
php artisan panel-backups:verify <uuid>   # şifreyi çöz, her girdiyi manifestoyla karşılaştır
php artisan panel-backups:test <uuid>     # geçici bir veritabanına geri yükle, satır sayılarını karşılaştır
php artisan panel-backups:fetch s3 <dosya> # bir arşivi uzak hedeften yedek dizinine kopyala
php artisan panel-backups:restore <uuid|dosya|yol>
```

`panel-backups:test` canlı veritabanına dokunmaz. Bir yedeğin gerçekten geri yüklendiğinden emin olmak için ara sıra çalıştırın. Bunun için geçici bir SQLite veritabanı kullanır. 1.0.8-beta.5 öncesinde yapılmış yerel kurulumlar gereken PHP eklentisini (`php8.4-sqlite3`) sonraki yükseltmeyle alır.

## 5. Panel yedekleri sayfası

*Yönetim → Panel yedekleri* her yedeği türü, durumu, içeriği, uzak kopyaları ve denetimlerinin sonuçlarıyla listeler; son denemeyi, son başarılı yedeği, son denetimi ve geri yükleme testini ve bir sonraki zamanlanmış yedeğin ne zaman çalışacağını gösterir. Bir yöneticinin orada ne yapabileceğini üç yetki belirler:

- **Panel yedeklerini görüntüleme** (`panel_backups.view`): sayfanın kendisi.
- **Panel yedeklerini alma, denetleme, indirme ve silme** (`panel_backups.manage`): *Şimdi yedekle*, *Denetle*, *Geri yüklemeyi test et*, *İndir* ve *Sil*. Bunlar kuyrukta çalışır; biri sürerken sayfa kendini yeniler. Buradan ya da zamanlamayla alınan yedek, alınır alınmaz denetlenir. İndirme parolayı yeniden sorar ve yalnızca isteyen yönetici için beş dakika geçerli bir bağlantı verir; `panel.backup_downloaded` olarak denetim kaydına yazılır. Bir yedeği silmek, arşivini burada ve bütün uzak hedeflerde siler.
- **Panel yedeklerini geri yükleme** (`panel_backups.restore`): *Geri yükle* parolayı sorar, yedeğin içeriğini (sürüm, tablolar ve satırlar, dosyalar) ve şemasının ve `APP_KEY`'inin panelinkiyle eşleşip eşleşmediğini gösterir; yalnızca panelin adı yeniden yazıldıktan sonra çalışır. Geri yükleme ardından aşağıda anlatıldığı gibi kuyrukta çalışır; sayfa adımlarını ve sonucunu gösterir.

Başarısız bir zamanlanmış ya da güncelleme öncesi yedek, *Zamanlanmış ya da güncelleme öncesi bir panel yedeği başarısız oldu* e-postasını gönderir (*Ayarlar → Bildirimler* altında) ve daha sonraki bir yedek başarılı olana kadar panoda görünür.

## 6. Geri yükleme

Geri yükleme, panelin bütün kayıtlarını, marka, simge ve tema dosyalarını yedektekilerle değiştirir. Yedekten sonra yapılan değişiklikler kaybolur. Proxmox'ta hiçbir şeyi değiştirmez: o tarihten sonra oluşturulan sunucular orada durmaya devam eder ve bir sonraki eşitlemeden sonra sapma olarak görünür.

```bash
php artisan panel-backups:restore proxmotion-20270110T023000Z-<uuid>.pmxbackup
```

Komut şunları yapar:

1. arşivi denetler; migration'ları koddakilerden farklı olan (kurulması gereken sürümü söyler) ya da başka bir `APP_KEY` ile alınmış yedeği reddeder (`--allow-different-app-key` verilmedikçe; bu durumda şifreli değerler okunamaz kalır);
2. mevcut durumu `pre_restore` olarak yedekler (örneğin veritabanı bozuksa `--no-safety-backup` ile atlanır);
3. paneli bakım moduna alır;
4. satırları değiştirir. Veritabanının kendisi başka bir şemadaysa, örneğin başarısız bir yükseltmeden sonra, önce boşaltılır ve kodun migration'larıyla yeniden kurulur (bkz. [ADR 0070](../../adr/0070-recovery.md));
5. dosyaları geri yükler ve yedek alındığında bekleyen veya çalışan bütün görevleri, toplu işlemleri ve siparişleri sonlandırır; böylece hiçbir şey (örneğin bir yeniden kurulum) ikinci kez çalışmaz. O sırada oluşturulan, yeniden kurulan veya silinen sunucular hata durumunda görünür: yeniden denemeden önce onları kontrol edin;
6. işçilere yeniden başlama sinyali verir ve paneli yeniden açar.

Yedeklerin ve yükseltmelerin geçmişi geri yüklemeden sonra da kalır. Geri yükleme `panel.backup_restored` olarak denetim kaydına yazılır.

Komut panel kapalıyken de çalışır; başarısız bir yükseltmeden sonra kullanabilirsiniz. Yeni bir sunucuya geri yükleme ya da bir yükseltmeyi geri alma için bkz. [Paneli kurtarma](panel-recovery.md).

## 7. Yükseltmeler

`proxmotion:upgrade`, bekleyen migration'ları çalıştırmadan önce bir `pre_update` yedeği alır. Başarısız bir yedek paneli bakım modunda tutar ve yükseltmeyi durdurur. Yedek anahtarı yoksa yalnızca uyarır. `--skip-backup` yedeği atlar; örneğin az önce bir yedek aldıysanız.
