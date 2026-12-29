# Yedek işleri

[English](../backup-jobs.md) · [ADR 0111](../../adr/0111-backup-jobs.md)

*Yedek işleri* tek bir soruyu yanıtlar: zamanlanmış yedeklerin hepsi gerçekten çalıştı mı? Sayfa *Operasyon* grubundadır
ve node'ları görme izni ister.

| Tür | Nerede kurulur | Neyi korur |
| --- | --- | --- |
| Yedek | Proxmox, *Datacenter → Backup* | Sunucunun tamamı, arşiv olarak |
| Replikasyon | Proxmox, VM'in *Replication* sekmesi | ZFS disklerinin başka node'daki kopyası. Yedek değildir: silinen dosya kısa süre sonra orada da silinir |
| Panelin sunucu yedekleri | Paketler ve sunucular | Yedek hakkı olan sunucular |
| Panelin kendi yedekleri | *Panel yedekleri* | Panelin veritabanı ve ayarları |

Panel, Proxmox'un işlerini her eşitlemede okur ve hiç değiştirmez. Yalnızca cluster'ın kaynak havuzundaki bir sunucuyu
kapsayan işler görünür. Ek yetki gerekmez.

## Durumlar ne anlama gelir

- **Son çalışma başarısız.** Neden Proxmox'un kendi iletisidir, örneğin `VM is locked (backup)`. Tam günlük Proxmox'ta
  *Tasks* altındadır.
- **Zamanı geldiğinde çalışmadı.** Planlanan başlangıçtan bir saat sonra hâlâ çalışma görülmedi. Genelde node kapalıdır
  ya da saatinde veya `pvescheduler` hizmetinde sorun vardır.
- **Son çalışmanın arşivleri yok.** İş başarılı bitti ama bazı sunucuların arşivi yok. İşe sonradan eklenmiş, kapalı bir
  node'da kalmış ya da arşivleri işin saklama kuralıyla silinmiş olabilir.
- **Son denemeler başarısız** (replikasyon). Proxmox 5, 10 ve 15 dakika sonra, ardından 30 dakikada bir yeniden dener.
  *No common base snapshot*, hedefteki kopyanın artık uymadığını söyler: hedefteki o diski kaldırın ya da işi yeniden
  oluşturun.

Bir arşivin bulunması geri yüklenebileceğini kanıtlamaz. Arada bir deneme sunucusuna geri yükleyin.

## Telefona bildirim

*Proxmox'un bir yedek veya replikasyon işi başarısız oldu ya da çalışmadı* olayını e-posta için *Ayarlar → Bildirimler*
altında, Telegram ve Discord için [Telegram ve Discord bildirimleri](chat-notifications.md) rehberindeki gibi açın. Bir
sorun bir kez, yedek işinin her yeni başarısızlığında yeniden bildirilir ve iş düzelince kendiliğinden kapanır.

Bir işin deposuna hiçbir düğüm erişemiyorsa size bu bildirilir. O yüzden düşen her iş için ayrıca bildirim gelmez.
Depo geri geldiğinde iş hâlâ sorunluysa o zaman bildirilir. *Bildirimler* sayfası aynı kesintiye ait olanları birlikte
listeler ([ADR 0112](../../adr/0112-incidents.md)).

QNAP NAS kullanıyorsanız QNAP'ın Qmanager uygulamasından da yararlanabilirsiniz. İletileri panelden değil NAS'tan alır,
bu yüzden panel kapalıyken de çalışır. NAS'ın kendi yürüttüğü işler (Hybrid Backup Sync gibi) yalnızca orada görünür.
