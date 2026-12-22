# IP havuzları ve ağ kartları

[English (canonical)](../ip-pools.md)

Sunucuların konumuna ve ağ modeline uygun havuzları **IP havuzları** sayfasında oluşturun. Köprüyü, isteğe bağlı VLAN etiketini, ağ önekini, ağ geçidini (yalnızca ağın bir geçidi varsa) ve DNS çözümleyicilerini ayarlayın. IPv4 adreslerini üretin, altyapı adreslerini ayırın ve sağlayıcının istediği sanal MAC adreslerini girin. Sunucunun ihtiyaç duyduğu her köprü düğümde bulunmalıdır; VLAN'ın düğüme ulaştırılması altyapı yöneticisi tarafından önceden yapılandırılmış olmalıdır.

Sunucu oluşturma sihirbazında birincil havuzu seçin, önce birincil adresi, ardından aynı konum ve ağ modelindeki herhangi bir etkin havuzdan ek adresleri işaretleyin. Planın gerektirdiği, işaretlenmemiş adresler birincil havuzdan alınır. Mevcut bir sunucuda **IP adreslerini düzenle**, sıradaki boş adresi veya belirli bir adresi ekler, adresleri kaldırır ve birincil adresi seçer. Havuz seçenekleri adresin düşeceği kartı, köprüyü ve VLAN'ı gösterir. Aynı köprü ve VLAN'daki bütün adresler tek bir kartı paylaşır. Bir sunucu en fazla dört kart kullanabilir; beşinci bir ağ, hiçbir adres ayrılmadan reddedilir.

Örneğin `vmbr0` üzerinde `203.0.113.0/29` ağı ve `203.0.113.1` ağ geçidiyle etiketsiz bir havuz, aynı köprüde VLAN **429** üzerinde `198.51.100.0/29` ağıyla ağ geçidi olmayan ek bir havuz oluşturun. Birincil adresi `203.0.113.2`, ek adresi `198.51.100.2` olan bir sunucu şunları alır:

| Kart | Köprü | VLAN | Adres |
|---|---|---|---|
| net0 | vmbr0 | etiketsiz | 203.0.113.2/29 |
| net1 | vmbr0 | 429 | 198.51.100.2/29 |

Varsayılan IPv4 yolu birincil havuzun ağ geçidini kullanır. Her kartın kendi MAC adresi, güvenlik duvarı işareti, tam IP süzgeci (o MAC'in IPv6 bağlantı yerel adresi dahil) ve port hızı sınırı vardır. Yalıtım, DHCP sunucusu engelleme ve yönlendirici duyurusu engelleme her kart için geçerlidir. Yeni bir kart, belirtilmişse ilk adresinin sağlayıcı MAC'ini kullanır; o karttaki diğer sağlayıcı MAC'leri bununla aynı olmalıdır. Aksi halde MAC'i Proxmox üretir ve panel onu korur.

Konuk aracısı ek kartları Linux, Windows ve FreeBSD'de MAC adresine göre yapılandırır ve yeniden başlatmalarda kalıcı tutar. Cloud-init yalnızca net0'ı yapılandırır; sonraki düzenlemeler ipconfig0'ı değiştirmez. Şablon betik geçersiz kılmaları, çok kartlı sunucularda kullanılmadan önce `cards` girdisini desteklemelidir: her kayıt `netN|MAC|primary4|gateway4|primary6|gateway6|cloud4|cloud6|virgülle-ayrılmış-ek-adresler` biçimindedir.

QEMU kartları normalde sunucu çalışırken eklenir veya kaldırılır. Proxmox bekleyen ağ değişiklikleri bildirirse, adreslerin uygulanmasını tamamlamak için sunucuyu panelden yeniden başlatın. Bir kartın son adresi kaldırılınca kart da kaldırılır. Var olan kart numaraları ve MAC'ler yeniden kurulum, sıfırdan yeniden oluşturma ve kurtarma sonrasında korunur; başka bir ağı birincil yapmak, onun kartını net0 ile yer değiştirir. LXC aynı numaraları `ethN` olarak kullanır; yönetici pilotu kart başına bir köprülü IPv4 adresi kabul eder (en fazla dört) ve diğer kaynak kısıtlamalarını korur.

Aynı konum içindeki taşımalar kartları korur ve hedefte bütün köprülerin bulunmasını gerektirir. Başka bir konuma taşımalar hedef adresleri ayırır ve ağları yeniden gruplar, artık gerekmeyen kartları kaldırır. Benimseme (adoption) VM'i değiştirmeden mevcut kartları kaydeder: seçilen havuzlar bu kartlarla eşleşmeli ve birincil ağ net0 üzerinde olmalıdır. Benimsenen VM'in panelde kaydı olmayan kartlarına, adressiz benimsenen sunucularda ise hiçbir karta dokunulmaz. Panelin kaldırdığı bir kart, anlık görüntüye dönüş veya geri yüklemeyle gelirse yeniden kaldırılır.

Bu özellik sahte Proxmox ile otomatik testlerle kapsanmıştır. Çok kartlı çalışırken ekleme ve konuk içi yapılandırma henüz açıkça izin verilmiş gerçek bir sistemde doğrulanmamıştır. Bkz. [ADR 0076](../../adr/0076-network-cards-per-vlan.md).

## Sunucuları kendi VLAN'ında tutmak

VLAN etiketi olmayan bir sunucu, kendi etiketini ekleyerek başka VLAN'lara ulaşamamalıdır.

- **VLAN destekli (VLAN aware) köprüler:** Panel yazdığı her kartta bunu kapatır. 1.0.8-beta.4'ten önce oluşturulan sunucular için **Sapma raporu**nu açın: *başka VLAN'lara ulaşabiliyor* denen kart, **IP adreslerini düzenle → Yeniden uygula** ile yeniden başlatmadan düzelir. Konteynerlerde *Yeniden uygula* yoktur: raporda adı geçen her karta (burada `net0`) seçeneği node üzerinde ekleyin, ardından konteyneri yeniden başlatın. Yalnızca yeniden başlatmak bir şeyi değiştirmez.

  ```bash
  pct set <vmid> -net0 "$(pct config <vmid> | sed -n 's/^net0: //p'),trunks=1"
  ```

- **Diğer Linux köprüleri:** Proxmox güvenlik duvarı burada etiketli paketlere varsayılan olarak bakmaz. Her node'da bakmasını sağlayın:

  ```bash
  echo 'net.bridge.bridge-nf-filter-vlan-tagged = 1' > /etc/sysctl.d/90-vlan-firewall.conf
  sysctl --system
  ```

  Proxmox VE 9.3.1'de (iptables güvenlik duvarı) yapılan denemede bu ayar başka VLAN'ın adresini durdurdu. nftables güvenlik duvarıyla denenmedi. Köprüyü VLAN destekli yapmak daha sağlam yoldur. Switch portunda da yalnızca kullandığınız VLAN'lara izin verin.
