# Panduan Fitur Ollama & Local LLM Chatbot

Fitur **Ollama & AI Chat** memungkinkan Anda menjalankan asisten AI lokal langsung di dalam dashboard **Postgres Manager** tanpa bergantung pada API cloud eksternal.

---

## 1. Fitur Utama

1. **Chatbot Local LLM dengan Streaming (SSE)**
   - Respons token-by-token secara real-time melalui endpoint `POST /api/llm/chat` (Server-Sent Events + header `X-Accel-Buffering: no` agar lancar melewati Nginx maupun Cloudflare Tunnel).
   - Riwayat percakapan disimpan di PostgreSQL (`llm_conversations` dan `llm_messages`) per pengguna.
   - Menampilkan metrik inferensi (jumlah token, kecepatan `tok/s`, durasi total).
2. **Konteks Skema Database Proyek (SQL Assistant)**
   - Pilih proyek PostgreSQL di toolbar chat (**Konteks DB**).
   - Backend membaca daftar tabel, kolom, tipe data, constraint `NOT NULL`, dan estimasi baris pada skema `public`, lalu menyisipkannya secara ringkas ke system prompt agar model kecil (seperti `qwen2.5:1.5b`) tetap akurat.
   - Klik tombol **Skema** untuk meninjau teks skema yang dikirim ke LLM.
3. **Eksekusi Query SQL Read-Only Aman**
   - Setiap blok kode ```` ```sql ```` pada balasan AI memiliki tombol **Jalankan (Read-Only)**.
   - Backend memvalidasi ketat bahwa query hanya berupa `SELECT`, `WITH`, atau `EXPLAIN` (menolak `INSERT`, `UPDATE`, `DELETE`, `DROP`, `ALTER`, `TRUNCATE`, `CREATE`, `GRANT`, multi-statement `;`), mengeksekusinya di dalam transaksi `BEGIN READ ONLY` dengan `statement_timeout = 5000ms`, dan membatasi output maksimal 100 baris.
4. **Manajemen Server & Model Ollama**
   - Deteksi status server Ollama (`/api/version`, `/api/tags`, `/api/ps`) serta fallback pembacaan manifest lokal (`/usr/share/ollama/.ollama/models/manifests` & `~/.ollama/models/manifests`) meskipun daemon sedang berhenti.
   - Tombol **Nyalakan Ollama** (untuk Admin/Super Admin bila Ollama berjalan lokal).
   - **Unduh Model Baru (`ollama pull`)** di latar belakang dengan progress bar real-time, melihat detail model (`/api/show`), dan menghapus model.
   - **Pengaturan Server**: ubah `URL Server Ollama` (misal ke node LAN/Tailscale dengan GPU) dan `Model Default`, serta atur `temperature`, `num_ctx`, dan preset System Prompt.

---

## 2. Persiapan Ollama di Server

Model bawaan yang direkomendasikan untuk server lokal/CPU ringan adalah **`qwen2.5:1.5b`** (~986 MB).

### Cek status & model yang sudah terpasang
```bash
ollama list
# atau bila memakai direktori model sistem:
OLLAMA_MODELS=/usr/share/ollama/.ollama/models ollama list
```

### Menjalankan Ollama Server
Jika memakai systemd:
```bash
sudo systemctl enable --now ollama
```
Atau jalankan manual:
```bash
OLLAMA_HOST=127.0.0.1:11434 OLLAMA_MODELS=/usr/share/ollama/.ollama/models ollama serve
```
Atau cukup klik tombol **Nyalakan Ollama** langsung dari tab **Ollama & AI Chat** (khusus Admin / Super Admin).

### Mengunduh model tambahan
```bash
ollama pull qwen2.5:1.5b
ollama pull llama3.2:1b
ollama pull qwen2.5-coder:1.5b
```
Atau unduh langsung dari modal **Model** di tab **Ollama & AI Chat**.

---

## 3. Hak Akses (RBAC)

| Role | Chat & Riwayat | Konteks DB & Read-Only SQL | Start Daemon / Pull & Hapus Model / Ubah URL Ollama |
|---|:---:|:---:|:---:|
| **Super Admin** | ✅ Semua proyek miliknya/server | ✅ | ✅ |
| **Admin Terbatas** | ✅ Proyek miliknya sendiri | ✅ Proyek miliknya sendiri | ✅ |
| **Operator (`user`)** | ✅ | ✅ Proyek miliknya sendiri | ❌ Hanya pakai model yang tersedia |

---

## 4. Ringkasan Endpoint API

Semua endpoint di bawah prefix `/api/llm` dilindungi middleware autentikasi (`auth`, `EnsureAdmin`):

| Method | Endpoint | Fungsi |
|---|---|---|
| `GET` | `/api/llm/status` | Status daemon Ollama, daftar model terpasang & aktif di RAM |
| `PUT` | `/api/llm/settings` | Simpan `base_url` dan `default_model` (Admin/Super Admin) |
| `POST` | `/api/llm/service/start` | Jalankan layanan Ollama lokal (Admin/Super Admin) |
| `POST` | `/api/llm/models/pull` | Mulai unduh model di background (Admin/Super Admin) |
| `GET` | `/api/llm/models/pull/{pullId}` | Cek progres unduhan model |
| `POST` | `/api/llm/models/show` | Ambil metadata/detail model |
| `DELETE` | `/api/llm/models` | Hapus model dari Ollama (Admin/Super Admin) |
| `GET` | `/api/llm/conversations` | Daftar percakapan milik user login |
| `POST` | `/api/llm/conversations` | Buat percakapan baru |
| `GET` | `/api/llm/conversations/{id}` | Muat detail percakapan beserta pesan |
| `PATCH` | `/api/llm/conversations/{id}` | Ubah judul/model/proyek/pengaturan percakapan |
| `DELETE` | `/api/llm/conversations/{id}` | Hapus percakapan |
| `GET` | `/api/llm/projects/{id}/schema` | Ambil ringkasan skema tabel PostgreSQL proyek |
| `POST` | `/api/llm/execute-sql` | Jalankan query `SELECT`/`WITH`/`EXPLAIN` read-only pada DB proyek |
| `POST` | `/api/llm/chat` | Kirim prompt & terima streaming SSE dari Ollama |

---

## 5. Integrasi Vercel + Tunnel HTTPS

Jika Anda mengakses frontend melalui **Vercel** (`https://postgres-manager.vercel.app`) dan backend melalui **Cloudflare Tunnel** / **ngrok**:
- Frontend cukup terhubung ke URL backend seperti biasa — semua panggilan Ollama diproksi oleh backend Laravel di server lokal Anda (`http://127.0.0.1:11434`), sehingga Ollama **tidak perlu diekspos ke internet publik**.
- Streaming SSE sudah dilengkapi header `X-Accel-Buffering: no` agar balasan muncul token demi token tanpa timeout 504 dari reverse proxy.
