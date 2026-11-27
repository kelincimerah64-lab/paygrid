# discord-alert-wa

Bot Discord yang membaca satu channel alert, lalu meneruskan setiap pesan ke grup WhatsApp lewat WAHA.

```
alert masuk channel Discord  ->  bot membaca (teks dan embed)  ->  POST ke WAHA  ->  grup WhatsApp
```

Pesan WhatsApp:

```
🚨 ALERT · #nama-channel

<isi alert>

🕒 20/11/2026 01:44:03 WIB
```

## Struktur

```
discord-alert-wa/
├── src/
│   ├── index.js        menyambung ke Discord, memasang pemantau
│   ├── config.js       membaca dan memeriksa .env
│   ├── forwarder.js    memilih pesan yang diteruskan, mengirim satu per satu
│   ├── format.js       teks + embed menjadi pesan WhatsApp, waktu WIB
│   └── waha.js         POST ke WAHA (/api/sendText), retry 3x
├── scripts/
│   ├── send-test.js    kirim alert contoh ke WhatsApp tanpa Discord
│   └── list-groups.js  daftar grup WhatsApp, untuk mencari WA_GROUP_ID
├── test/               tes otomatis, tanpa jaringan
├── ecosystem.config.cjs   pengaturan pm2
├── .env.example
└── package.json
```

## Persiapan

1. **Bot Discord.** Developer Portal, New Application, tab Bot, Reset Token. Di Privileged Gateway Intents, **nyalakan Message Content Intent**. Tanpa itu isi pesan dan embed tidak terbaca.
2. **Undang bot.** OAuth2, URL Generator, scope `bot`, izin **View Channels** dan **Read Message History**. Buka URL-nya dan pilih servernya.
3. **ID channel.** Discord, Advanced, nyalakan Developer Mode. Klik kanan channel alert, Copy Channel ID. Kalau kamu tidak ada di servernya, minta admin mengundang bot, lalu jalankan `npm run channels`: bot mencetak semua server dan channel yang dilihatnya beserta ID-nya, tanpa kamu perlu bergabung.
4. **WAHA.** Butuh alamat server WAHA, API key, dan nama sesi yang berstatus WORKING. Nomor di sesi itu harus sudah menjadi anggota grup tujuan.
5. **Isi `.env`.** Di `.env` PayGrid (root repo, bagian bawah), atau salin `.env.example` menjadi `.env` di folder ini. Bot membaca `.env` di foldernya dulu, lalu `.env` PayGrid.
6. **Cari ID grup.** Isi `WAHA_URL`, `WAHA_API_KEY`, dan `WAHA_SESSION` dulu, lalu jalankan `npm run groups`. Salin ID grup yang benar (berakhiran `@g.us`) ke `WA_GROUP_ID`.

## Menjalankan

```bash
npm install
npm start
```

Log yang benar: `Login sebagai NamaBot#0000. Memantau channel 123...`

### Supaya jalan terus (pm2)

```bash
npm install -g pm2
pm2 start ecosystem.config.cjs
pm2 save
pm2 startup        # jalankan perintah yang dicetak, supaya hidup lagi setelah server restart (Linux)
pm2 logs discord-alert-wa
pm2 restart discord-alert-wa    # setelah mengubah .env
```

Di Windows, `pm2 startup` tidak tersedia. Untuk server sebaiknya pakai Linux.

## Cara tes

1. **Tes otomatis, tanpa jaringan dan tanpa token:** `npm test`. Memeriksa konfigurasi, format pesan, waktu WIB, retry, dan urutan kirim.
2. **Kirim alert contoh ke WhatsApp, tanpa Discord:** `npm run test:send`. Hanya butuh variabel WAHA dan `WA_GROUP_ID`. Pesan berjudul `[TES]` masuk ke grup.
3. **Tes dari ujung ke ujung, tanpa menunggu alert asli.** Di channel alert buat webhook (Edit Channel, Integrations, Webhooks), lalu kirim embed contoh. Ganti `URL_WEBHOOK`:

   ```bash
   curl -H "Content-Type: application/json" -d '{"embeds":[{"title":"[TES] Alert","description":"**Performed By**\n• User: Admin","fields":[{"name":"IP Address","value":"`203.0.113.10`"}]}]}' "URL_WEBHOOK"
   ```

   Bot yang berjalan menangkap pesan itu dan meneruskannya ke grup WhatsApp.

## Perilaku

- `WA_GROUP_ID` boleh berisi beberapa tujuan dipisah koma: ID grup dan/atau nomor HP (`08...` dianggap nomor Indonesia). Tujuan yang gagal tidak menghentikan tujuan lain.
- Hanya channel di `ALERT_CHANNEL_ID` yang dibaca, satu atau beberapa ID dipisah koma. Header pesan WhatsApp menyebut channel asalnya, misalnya `🚨 ALERT · #kitatrust-login`. Kalau `ALERT_KEYWORDS` diisi, hanya pesan yang mengandung salah satu katanya yang diteruskan. Pesan dari bot atau webhook lain **tidak difilter**, karena alert datang dari sana. Satu-satunya yang dilewati adalah pesan bot ini sendiri.
- Kalau `ALERT_KNOWN_IPS` diisi, alert yang memuat `IP Address` diberi label di bawah header: `✅ IP dikenal` kalau semua IP-nya ada di daftar, selain itu `⚠️ IP TIDAK DIKENAL`. Tidak ada alert yang dibuang karena IP.
- Teks biasa dan embed (title, description, fields) dibaca dua-duanya. `**tebal**` Discord diubah menjadi `*tebal*` WhatsApp.
- Kirim gagal (jawaban bukan 2xx, atau jaringan putus): diulang 3 kali setelah percobaan pertama (jeda 3, 6, 9 detik), lalu dicatat sebagai error dan bot lanjut ke alert berikutnya. Bot tidak berhenti.
- Alert yang datang bersamaan dikirim satu per satu sesuai urutan.
- Pesan lebih dari 3500 karakter dipotong supaya diterima WhatsApp.
- Kalau sesi WAHA tidak berstatus WORKING, pengiriman gagal dan tercatat di log. Pantau log secara berkala.
