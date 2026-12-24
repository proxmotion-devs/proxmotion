# Export and download server backups

[Türkçe](tr/backup-exports.md) · [ADR 0074](../adr/0074-customer-backups.md)

These controls handle a server's recorded QEMU vzdump archives. They are separate from **Panel backups**. A copy cannot be used for a panel restore and consumes no restore slot. Proxmox VE provides archive attributes only. Backups on a Proxmox Backup Server can be downloaded but not exported, see [Proxmox Backup Server](#proxmox-backup-server).

## Give the panel read-only access

On **Clusters**, find the node and storage next to **Use for backups**. **Backup reader** starts disabled. Choose one of the following methods with the manage storages permission. Point it at the same storage root that holds `dump/`. A wrong storage could contain an unrelated guest with the same VMID and timestamp. Use a dedicated, trusted share without symlinks or guest write access. The reader checks the recorded storage, VMID, file name and size. It never connects to a hypervisor by SSH.

* **Native install.** Mount the storage on the panel host. For example, with an NFS share already exported read-only to the panel, create `/srv/archives` and run `mount -t nfs -o ro,nosuid,nodev,noexec storage.example.com:/archives /srv/archives`. Persist the equivalent mount in the host's mount configuration. Give the web and worker accounts read and directory traversal permission. Select **Read-only mount** and enter `/srv/archives`.
* **Production Compose.** Mount the same share on the Docker host first. Add these entries in a Compose override and recreate the web and worker services with the override. Keep the existing panel storage volume. Enter the container path `/mnt/archives` in the reader.

```yaml
services:
  web:
    volumes:
      - /srv/archives:/mnt/archives:ro
  worker:
    volumes:
      - /srv/archives:/mnt/archives:ro
```

* **SFTP.** Use a read-only account on a separate storage service. Enter its host, port, username, password or unencrypted private key, absolute storage directory and OpenSSH SHA256 host key fingerprint. Obtain the fingerprint independently from the storage administrator. The panel checks it before authentication. Do not enter a hypervisor account.
* **Windows or NAS share (SMB).** For a share that Proxmox itself uses as an *SMB/CIFS* storage, for example on a QNAP or Synology. Enter the server, the share, the folder that contains `dump` (empty for the share itself) and a read-only account. See [Windows and NAS shares](#windows-and-nas-shares).

Save and press **Test**. This checks the newest recorded backup in scope. A successful test reads one byte. Repeat on each node whose storage holds backups. A configured reader makes eligible files appear downloadable. A missing mount or unreadable file can still prevent a transfer.

## Configure destinations

Open **Backup targets** with unrestricted scope and the manage backup targets permission. Create an active destination with a dedicated account and a provider-side storage quota. A NAS or MinIO on a private network works. The panel refuses loopback, link-local and cloud metadata addresses and pins the connection to a resolved address.

* For **S3**, supply an HTTPS origin without a path, region, bucket, access key and secret key. Use a path-style endpoint supporting multipart writes, ranged reads, metadata, abort and delete. Allow HTTP only if you accept that anyone on the path may read or modify the archive. Set a bucket lifecycle rule to abort incomplete multipart uploads if a worker dies before recording the upload ID. Versioned buckets may retain old versions after deletion.
* For **SFTP**, supply the same connection fields as above with a separate account allowed to write, read, list and delete files in an existing dedicated directory. Ensure enough space for the entire archive.
* For a **Windows or NAS share (SMB)**, supply the server, share, folder and an account that may write and delete there. See [Windows and NAS shares](#windows-and-nas-shares).
* For **Google Drive**, an Owner connects the account first. See [Connect Google Drive](#connect-google-drive). Check that the Drive has room for whole archives: a full one fails the copy.

Retention counts days from completion. Empty keeps the object indefinitely. Edits affect future copies. Disable a target to stop new use. Register a new target for a different connection. Keep the previous credentials usable until cleanup finishes. To offer exports to customers, enable the target for customers and select it under **Packages**. Empty package selections offer no targets.

## A download address of its own

Customers' links lead to the panel's address unless you set another one, such as `https://mirror.example.com` ([ADR 0086](../adr/0086-download-address.md)). A link then reads `https://mirror.example.com/<server>/<backup>?…`. It works once and for 60 seconds. Once the address is saved, no page of the panel opens under that name, not even the sign-in page.

1. Point the name to the panel's server in DNS.
2. **Native install:** run `sudo bash install.sh` again with `--download-domain mirror.example.com`. With `--letsencrypt` it also gets the certificate. `--download-domain none` removes the name again. **Compose:** add the name to your TLS proxy with the same target as the panel, passing on the `Host` header. Turn off response buffering for it.
3. Enter the address under *Panel settings → Backups → Address for downloads*. Until then the whole panel opens under the new name.
4. Open the address in a browser. It should answer *Not found.* Then download a backup from a server's page.

If the panel opens only from chosen addresses (*Panel settings → Security*), downloads still work from everywhere.

## Proxmox Backup Server

A backup on a Proxmox Backup Server is downloaded as `backup-<hostname>-<time>.tar.gz`, which holds the raw image of every disk (`drive-scsi0.img`). The panel reads it with an API token of its own, never with the login Proxmox VE uses.

1. On Proxmox Backup Server create a user (*Configuration → Access Control → User Management*) and an API token for it (*API Token*). Copy the secret.
2. Under *Datastore → your datastore → Permissions* give the role `DatastoreReader` to the user **and** to the token. In a namespace, give it on that namespace.
3. In the panel open **Clusters**, press **Backup reader** next to the storage and choose **Proxmox Backup Server**. Enter the server, port 8007, the datastore, the namespace, the token ID (`panel@pbs!download`), its secret and the certificate's fingerprint from *Dashboard → Show Fingerprint*.
4. Save and press **Test**. Allow the panel's address to reach port 8007.

A few things differ from other storages:

* The browser shows no total size, as the archive is packed while it is sent. An interrupted download fails in the browser and has to start again. A cut archive fails to unpack with *unexpected end of file*.
* Encrypted backups cannot be downloaded. Only Proxmox VE has their key.
* They cannot be copied to a backup target. Use a sync job of Proxmox Backup Server for a second copy.
* After a new certificate on the backup server, enter its new fingerprint.

To use the image, unpack it (`tar xzf backup-….tar.gz`) and attach it to a VM, for example with `qm disk import <vmid> drive-scsi0.img <storage>`.

## Windows and NAS shares

The panel reaches Windows servers and NAS devices such as QNAP and Synology over SMB 2 or newer on port 445, by IPv4.

1. Create a share for the copies and an account of its own that reaches nothing else. A folder has to exist before it is entered. Use only a file server you run yourself, and no DFS links in the folder: the panel follows them to the other server and signs in there with the same account.
2. Switch on SMB encryption on the file server. On a QNAP it is in *Control Panel → Network & File Services → Win/Mac/NFS → Advanced*, on Windows run `Set-SmbShare -Name backups -EncryptData $true`. The panel encrypts when the server can and only signs the traffic when it cannot.
3. Allow the panel's address to reach port 445 of the file server. Never open that port to the internet.
4. Panel backups: as an Owner open **Panel settings → Backups → Windows or NAS share (SMB) → Set it up**, save and press **Test the target**. Copies of server backups: add a **Backup target** of that type.

The panel needs the PHP extension `smbclient`. The images and the installer bring it. If the panel says it is missing on a native install, run `apt-get install php8.4-smbclient` and restart `php8.4-fpm` and `proxmotion-worker`.

## Connect Google Drive

1. In the [Google Cloud console](https://console.cloud.google.com/) create a project and switch on the **Google Drive API**.
2. Set up the consent screen (**Google Auth Platform**) with the scope `https://www.googleapis.com/auth/drive.file`, then publish the app. While it is in *Testing*, Google ends the sign-in after seven days.
3. Create an OAuth client of the type **TVs and Limited Input devices**.
4. As an Owner open **Panel settings → Backups → Google Drive → Set it up**, enter the client ID and secret and save.
5. Press **Sign in to Google**, open the page of Google, sign in with the account that will hold the copies and enter the code. Use an account of its own, not a personal one.
6. Press **Test the target**.

The panel sees only the files it made itself. Panel backups go to the folder *Proxmotion panel backups*, copies of server backups to *Proxmotion server backups*. A Drive target keeps its account: after signing in to another account, add a new target. To restore on a new server, connect the same client and account there first, or download the archive from Drive.

## Transfers and limits

On the server's **Backups** tab choose **Export** or **Download**. Each has its own permission. A queued export pins the backup through verification. The panel processes at most two copy jobs at a time. A job copies for about 20 seconds, then lets other work go first and continues. Transfer errors are retried twice. The panel resumes at part boundaries and checks the destination size and SHA256 against the bytes read from the source. Progress can show all bytes copied while verification runs. Check **Errors** for failures. Every ten minutes `backups:prune-exports` retries cleanup, removes expired objects and fails transfers idle for two hours. Deleting a source removes download access. Remote objects remain until their own expiry.

The billing API lists allowed destinations and progress. Check customer ownership and step-up authorization before requesting a link. Five requests per server per minute are allowed. Open the single-use link on the console host within 60 seconds. Downloads last at most six hours, without ranges or resume. Request a new link after interruption. **Panel settings → Backups** limits simultaneous downloads (default two). Leave PHP workers free for other requests. A full service replies 503. Keep query strings out of upstream proxy and analytics logs. Use the supplied nginx location and HTTPS.

**Verification** (2026-12-22, PVE 9.3.1): a 370 MB archive read through SFTP, copied to an OpenSSH server and to MinIO and downloaded, each with the checksum of the storage. Mounted shares, hosted S3 providers, long-running streams through production proxies, WHMCS and WISECP remain unverified.
