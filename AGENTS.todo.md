
## 🐛 Known bug found by tear property tests (2026-12-13)
- `getDomainKeyFromOrigin()` in `src/functions.php` strips both ports 80 and 443 regardless of scheme, so `http://example.com:443` and `https://example.com:80` both resolve to the `example.com` domain key. Only the scheme's own default port should be stripped (see the property marked expected-failing in `tests/tear/functions.pbt.test.ts`).

## 🔧 Blockierte Composer-Majors (2026-08-23)
- **guzzle 8** (transitiv): blockiert durch `league/oauth2-client 2.9.0` (erlaubt nur guzzle ^6/7; 3.x nur dev). Geliefert via `league/oauth2-google 5.0.0`. Ersatz (rohe guzzle-Calls) nicht ratsam — `league/oauth2-client` ist der PHP-Standard. Warten auf stabile `league/oauth2-client 3.0`. form2email benötigt guzzle 8 nicht.
