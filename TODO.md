# TODO — Fleet Monitor

## Security-Audit 08.12.2026

### ✅ Erledigt (Commit 21c231f)
- [x] `data.php`: cleanup nur POST + Session (CSRF-Schutz)
- [x] `data.php`: `db()` statt eigenem PDO (zentrale Konfiguration)
- [x] `data.php`: server_id LIMIT 20 (Response-DoS verhindert)
- [x] `data.php`: ingest Whitelist für erlaubte Keys (array_merge-Schutz)
- [x] `data.php`: requests IPs nur für Session-Nutzer
- [x] `data.php`: json_encode Flags (JSON_INVALID_UTF8_SUBSTITUTE|JSON_HEX_TAG|JSON_HEX_AMP)
- [x] `data.php`: decode_last Whitelist für Spaltennamen (SQL-Injection-Schutz)

### 🔴 Offen — Kritisch
- [x] `fleet-api.php`: server_id-Filter implementieren (ignoriert aktuell server_id → vermischt Daten) — **Commit 30a4a11**
- [ ] `fleet-api.php`: Client-IPs nur für Session-Nutzer (nicht für alle Geräteschlüssel) — **nicht vorhanden in fleet-api.php**

### 🟡 Offen — Mittel
- [ ] `auth.php`: CSRF-Token für destruktive Operationen (cleanup, delete, etc.)
- [ ] `config.php`: MM_DB_PATH Umgebungsvariable dokumentieren

### 🟢 Offen — Niedrig
- [ ] `data.php`: toter Code entfernen (`$host` wird gelesen aber nicht verwendet)
- [ ] `data.php`: PDO-Verbindung zentralisieren (alle `new PDO` durch `db()` ersetzen)

---

## Sonstige Aufgaben

### 🔴 Hoch
- [ ] Reflection-Batch überwachen (läuft stündlich, 20 Dok/h, fertig ~12.12.)
- [ ] Brain-Atlas Nacht-Kette morgens prüfen (night_chain.sh)

### 🟡 Mittel
- [ ] Halogen-Restart für Sampling-Params (wartet auf Sascha-ok)
- [ ] NK-2025-Versand (wartet auf Go)

### 🟢 Niedrig
- [ ] Cron bffacf68 (Halogen-Update-Check) nach 21.12. entfernen
- [ ] Update-Snapshots ~14.12. aufräumen (1.8 GiB)
- [ ] matrix plugin update vor 31.12.

---

**Letztes Update:** 08.12.2026 16:05  
**Audit-Bericht:** /tmp/fair_comparison.md