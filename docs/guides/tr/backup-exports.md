# Sunucu yedeklerini dışa aktarma ve indirme

[English](../backup-exports.md) · [ADR 0074](../../adr/0074-customer-backups.md)

Bu işlemler sunucunun kayıtlı QEMU vzdump arşivleri içindir. **Panel yedekleri** ayrı yönetilir. Kopya geri yükleme yuvası kullanmaz ve panel üzerinden geri yüklenemez. Proxmox VE yalnızca arşiv özelliklerini sağlar. Proxmox Backup Server üzerindeki yedekler indirilebilir ama dışa aktarılamaz, bkz. [Proxmox Backup Server](#proxmox-backup-server).

## Panele salt okunur erişim verin

**Kümeler** sayfasında düğümü ve **Yedekler için kullan** seçeneğini bulun. **Yedek okuyucusu** başlangıçta kapalıdır. Depolama yönetimi izniyle aşağıdaki yöntemlerden birini seçin. Yolu `dump/` dizinini içeren aynı depolama köküne ayarlayın. Yanlış depolamada aynı VMID ve zaman damgasına sahip başka bir sanal makine olabilir. Sembolik bağlantı içermeyen, konukların yazamadığı güvenilir bir paylaşım kullanın. Okuyucu kayıtlı depolamayı, VMID'yi, dosya adını ve boyutunu denetler. Hipervizöre SSH bağlantısı kurmaz.

* **Yerel kurulum.** Depolamayı panel makinesine bağlayın. Örneğin panele salt okunur olarak açılmış NFS paylaşımı için `/srv/archives` dizinini oluşturup `mount -t nfs -o ro,nosuid,nodev,noexec storage.example.com:/archives /srv/archives` komutunu çalıştırın. Bağlantıyı sistem ayarlarında kalıcı yapın. Web ve kuyruk çalışanlarına okuma ve dizinlere erişim izni verin. **Salt okunur bağlama noktası** seçeneğine `/srv/archives` girin.
* **Üretim ortamında Compose.** Önce aynı paylaşımı Docker makinesine bağlayın. Compose ek yapılandırmasına aşağıdaki satırları ekleyin ve web ile worker servislerini bu ayarlarla yeniden oluşturun. Mevcut panel depolama birimini koruyun. Okuyucuya konteyner içindeki `/mnt/archives` yolunu girin.

```yaml
services:
  web:
    volumes:
      - /srv/archives:/mnt/archives:ro
  worker:
    volumes:
      - /srv/archives:/mnt/archives:ro
```

* **SFTP.** Ayrı bir depolama servisinde salt okunur bir hesap kullanın. Sunucu, port, kullanıcı adı, parola veya şifresiz özel anahtar, mutlak depolama dizini ve OpenSSH SHA256 sunucu anahtarı parmak izini girin. Parmak izini depolama yöneticisinden bağımsız bir kanalla alın. Panel kimlik doğrulamadan önce parmak izini denetler. Hipervizör hesabı girmeyin.
* **Windows veya NAS paylaşımı (SMB).** Proxmox'un kendisinin *SMB/CIFS* depolaması olarak kullandığı bir paylaşım için, örneğin QNAP veya Synology üzerinde. Sunucuyu, paylaşımı, `dump` klasörünü içeren klasörü (paylaşımın kendisi için boş) ve salt okunur bir hesabı girin. Bkz. [Windows ve NAS paylaşımları](#windows-ve-nas-paylaşımları).

Kaydedip **Sına** düğmesine basın. Kapsamdaki en son kayıtlı yedekten bir bayt okunur. Yedek tutan her düğümde işlemi yineleyin. Okuyucu yapılandırıldığında uygun arşivler indirilebilir görünür. Bağlantı kesilirse veya dosya okunamazsa aktarım başarısız olabilir.

## Hedefleri yapılandırın

Sınırsız kapsam ve yedek hedeflerini yönetme izniyle **Yedek hedefleri** sayfasını açın. Ayrı bir hesapla etkin bir hedef oluşturun. Depolama kotasını sağlayıcı tarafında belirleyin. Özel ağdaki bir NAS veya MinIO kullanılabilir. Panel geri döngü, bağlantı yerel ve bulut üst veri adreslerini reddeder ve bağlantıyı çözümlenen adrese sabitler.

* **S3** için yol içermeyen HTTPS uç noktasını, bölgeyi, kovayı, erişim anahtarını ve gizli anahtarı girin. Yol tabanlı adreslemeyi, çok parçalı yazmayı, aralıklı okumayı, üst veri sorgulamayı, iptali ve silmeyi destekleyen bir uç nokta kullanın. HTTP üzerinden aktarılan arşivi ağdaki kişiler okuyabilir veya değiştirebilir. Çalışan yükleme kimliğini kaydedemeden durursa yarım yüklemeleri iptal edecek bir yaşam döngüsü kuralı tanımlayın. Sürüm tutan kovalar silme sonrasında eski sürümleri saklayabilir.
* **SFTP** için yukarıdaki bağlantı alanlarını doldurun. Mevcut bir dizinde yazma, okuma, listeleme ve silme yetkileri olan ayrı bir hesap kullanın. Arşivin tamamı için yeterli alan ayırın.
* **Windows veya NAS paylaşımı (SMB)** için sunucuyu, paylaşımı, klasörü ve orada yazıp silebilen bir hesabı girin. Bkz. [Windows ve NAS paylaşımları](#windows-ve-nas-paylaşımları).
* **Google Drive** için önce bir Sahip hesabı bağlar. Bkz. [Google Drive'ı bağlama](#google-driveı-bağlama). Drive'da arşivlerin tamamına yetecek yer olduğunu denetleyin: dolu bir Drive kopyayı başarısız kılar.

Saklama süresi tamamlanma gününden itibaren hesaplanır. Boş bırakılırsa kopya süresiz saklanır. Değişiklikler gelecekteki kopyalara uygulanır. Yeni kullanımı durdurmak için hedefi devre dışı bırakın. Bağlantıyı değiştirmek için yeni hedef ekleyin. Temizlik bitene kadar önceki kimlik bilgilerini geçerli tutun. Müşteriler için hedefi etkinleştirin ve **Paketler** altında seçin. Boş seçim müşteriye hedef sunmaz.

## Ayrı indirme adresi

Başka bir adres girmezseniz müşterilerin bağlantıları panelin adresine gider. `https://mirror.example.com` gibi ayrı bir adres verebilirsiniz ([ADR 0086](../../adr/0086-download-address.md)). Bağlantı o zaman `https://mirror.example.com/<sunucu>/<yedek>?…` biçimindedir, bir kez ve 60 saniye geçerlidir. Adres kaydedildikten sonra bu adda panelin hiçbir sayfası, giriş sayfası da açılmaz.

1. Alan adını DNS'te panel sunucusuna yönlendirin.
2. **Doğrudan kurulum:** `sudo bash install.sh` komutunu `--download-domain mirror.example.com` ile yeniden çalıştırın. `--letsencrypt` kullanıyorsanız sertifikayı da alır. `--download-domain none` adı yeniden kaldırır. **Compose:** adı TLS proxy'nize panelle aynı hedefe ekleyin, `Host` başlığını aynen iletin ve bu ad için yanıt tamponlamayı kapatın.
3. Adresi *Panel ayarları → Yedekler → İndirme adresi* alanına girin. O zamana kadar panelin tamamı yeni adda da açılır.
4. Adresi tarayıcıda açın. *Bulunamadı.* yanıtı gelmelidir. Ardından bir sunucunun sayfasından yedek indirin.

Panel yalnızca belirli adreslerden açılıyorsa (*Panel ayarları → Güvenlik*) indirmeler yine her yerden çalışır.

## Proxmox Backup Server

Proxmox Backup Server üzerindeki bir yedek `backup-<hostname>-<zaman>.tar.gz` olarak iner ve her diskin ham imajını içerir (`drive-scsi0.img`). Panel bunu kendine ait bir API token ile okur, Proxmox VE'nin kullandığı girişle asla okumaz.

1. Proxmox Backup Server'da bir kullanıcı (*Configuration → Access Control → User Management*) ve ona ait bir API token (*API Token*) oluşturun. Secret'ı kopyalayın.
2. *Datastore → datastore'unuz → Permissions* altında `DatastoreReader` rolünü hem kullanıcıya **hem de** token'a verin. Namespace kullanıyorsanız rolü o namespace üzerinde verin.
3. Panelde **Clusters** sayfasını açın, depolamanın yanındaki **Yedek okuyucu** düğmesine basın ve **Proxmox Backup Server**'ı seçin. Sunucuyu, 8007 portunu, datastore'u, namespace'i, token ID'sini (`panel@pbs!download`), secret'ı ve *Dashboard → Show Fingerprint* altındaki sertifika parmak izini girin.
4. Kaydedin ve **Test**'e basın. Panelin adresinin 8007 portuna erişmesine izin verin.

Diğer depolamalardan farkları:

* Arşiv gönderilirken paketlendiği için tarayıcı toplam boyutu göstermez. Yarıda kalan indirme tarayıcıda hata verir ve baştan başlar. Eksik arşiv açılırken *unexpected end of file* hatası verir.
* Şifreli yedekler indirilemez. Anahtarları yalnızca Proxmox VE'dedir.
* Yedek hedefine kopyalanamazlar. İkinci bir kopya için Proxmox Backup Server'ın sync job özelliğini kullanın.
* Yedek sunucusunun sertifikası değişirse yeni parmak izini girin.

İmajı kullanmak için arşivi açın (`tar xzf backup-….tar.gz`) ve bir VM'e bağlayın, örneğin `qm disk import <vmid> drive-scsi0.img <storage>`.

## Windows ve NAS paylaşımları

Panel, Windows sunucularına ve QNAP, Synology gibi NAS cihazlarına IPv4 üzerinden, 445 numaralı portta SMB 2 veya üstüyle bağlanır.

1. Kopyalar için bir paylaşım ve başka hiçbir yere erişemeyen ayrı bir hesap oluşturun. Klasör, yazılmadan önce var olmalıdır. Yalnızca kendi yönettiğiniz bir dosya sunucusunu kullanın ve klasörde DFS bağlantısı bulundurmayın: panel bu bağlantıları izler ve diğer sunucuda aynı hesapla oturum açar.
2. Dosya sunucusunda SMB şifrelemesini açın. QNAP'ta *Denetim Masası → Ağ ve Dosya Hizmetleri → Win/Mac/NFS → Gelişmiş* altındadır, Windows'ta `Set-SmbShare -Name backups -EncryptData $true` çalıştırın. Panel, sunucu destekliyorsa trafiği şifreler, desteklemiyorsa yalnızca imzalar.
3. Panelin adresinin dosya sunucusunun 445 numaralı portuna erişmesine izin verin. Bu portu asla internete açmayın.
4. Panel yedekleri: Sahip olarak **Panel ayarları → Yedekler → Windows veya NAS paylaşımı (SMB) → Ayarla** sayfasını açın, kaydedin ve **Hedefi dene**'ye basın. Sunucu yedeklerinin kopyaları: bu türde bir **Yedek hedefi** ekleyin.

Panelin PHP `smbclient` eklentisine ihtiyacı vardır. İmajlar ve kurulum betiği bunu getirir. Panel, native kurulumda eklentinin eksik olduğunu söylerse `apt-get install php8.4-smbclient` çalıştırın ve `php8.4-fpm` ile `proxmotion-worker` servislerini yeniden başlatın.

## Google Drive'ı bağlama

1. [Google Cloud konsolunda](https://console.cloud.google.com/) bir proje oluşturun ve **Google Drive API**'yi açın.
2. İzin ekranını (**Google Auth Platform**) `https://www.googleapis.com/auth/drive.file` kapsamıyla ayarlayın, ardından uygulamayı yayımlayın. *Testing* durumunda kaldıkça Google girişi yedi gün sonra sonlandırır.
3. **TVs and Limited Input devices** türünde bir OAuth istemcisi oluşturun.
4. Sahip olarak **Panel ayarları → Yedekler → Google Drive → Ayarla** sayfasını açın, istemci kimliğini ve gizli anahtarını girip kaydedin.
5. **Google ile giriş yap**'a basın, Google sayfasını açın, kopyaları tutacak hesapla giriş yapın ve kodu girin. Kişisel hesabınızı değil, buna ayrılmış bir hesabı kullanın.
6. **Hedefi dene**'ye basın.

Panel yalnızca kendi oluşturduğu dosyaları görür. Panel yedekleri *Proxmotion panel backups*, sunucu yedeklerinin kopyaları *Proxmotion server backups* klasörüne gider. Bir Drive hedefi hesabını korur: başka bir hesaba giriş yaptıktan sonra yeni bir hedef ekleyin. Yeni bir sunucuda geri yüklemek için önce orada aynı istemciyi ve hesabı bağlayın ya da arşivi Drive'dan indirin.

## Aktarımlar ve sınırlar

Sunucunun **Yedekler** sekmesinden **Dışa aktar** veya **İndir** seçin. Her işlem ayrı izin gerektirir. Kuyruktaki dışa aktarma doğrulama bitene kadar yedeğin silinmesini engeller. Panel aynı anda en fazla iki kopyalama işi çalıştırır. Her iş yaklaşık 20 saniye kopyalar, sonra diğer işlere sıra verip devam eder. Aktarım hatalarında iki kez daha denenir. Panel parça sınırlarından devam eder ve hedefin boyutunu ve SHA256 değerini kaynaktan okunan verilerle karşılaştırır. Doğrulama sürerken tüm baytlar kopyalanmış görünebilir. Sorunlar için **Hatalar** sayfasını inceleyin. `backups:prune-exports` her on dakikada bir temizliği yeniden dener, süresi dolan nesneleri siler ve iki saat ilerlemeyen aktarımları başarısız sayar. Kaynak silinirse indirme erişimi kalkar. Uzak kopyalar kendi süreleri dolana kadar saklanır.

Faturalama API'si izinli hedefleri ve ilerlemeyi gösterir. Bağlantı istemeden önce müşterinin hizmet sahibi olduğunu ve ek doğrulamayı geçtiğini kontrol edin. Sunucu başına dakikada beş istek kabul edilir. Tek kullanımlık bağlantıyı 60 saniye içinde konsolla aynı alan adında açın. İndirme en fazla altı saat sürer. Aralık ve kaldığı yerden devam desteklenmez. Kesintiden sonra yeni bağlantı isteyin. **Panel ayarları → Yedekler** altında eş zamanlı indirme sınırını ayarlayın (varsayılan iki). Diğer istekler için PHP çalışanı ayırın. Tüm yuvalar doluysa 503 döner. Üst vekil ve analiz günlüklerine sorgu dizelerini kaydetmeyin. Sağlanan nginx yapılandırmasını ve HTTPS kullanın.

**Doğrulama** (2026-12-22, PVE 9.3.1): 370 MB’lık bir arşiv SFTP ile okundu, bir OpenSSH sunucusuna ve MinIO’ya kopyalandı ve indirildi; hepsinin sağlama toplamı depolamadakiyle aynıydı. Bağlanmış paylaşımlar, barındırılan S3 sağlayıcıları, üretim vekilleri üzerinden uzun indirmeler, WHMCS ve WISECP henüz doğrulanmadı.
