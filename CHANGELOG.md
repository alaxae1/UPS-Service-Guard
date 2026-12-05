# Changelog

Wszystkie istotne zmiany w tym projekcie. Format: [Keep a Changelog](https://keepachangelog.com/pl/1.1.0/),
wersjonowanie: [Semantic Versioning](https://semver.org/lang/pl/).

## [Unreleased]

## [0.1.1] - 2026-12-05

### Fixed
- Zapis ustawień i wszystkie przyciski WebGUI (test dry-run, wykonanie etapu, przywracanie, hook) kończyły się
  błędem „invalid CSRF token - reload the page”. Unraid (`local_prepend.php`) po sprawdzeniu tokenu usuwa
  `csrf_token` z `$_POST`, więc własna kontrola w `api.php` nigdy go nie widziała. Strona wysyła teraz token
  również jako `ug_csrf` (i w nagłówku `X-CSRF-Token`), a nowa klasa `Csrf` odczytuje `var.ini` z obu lokalizacji
  Unraid i sprawdza go porównaniem odpornym na timing.

### Added
- Test regresyjny uruchamiający prawdziwe `api.php` za emulacją `local_prepend.php` Unraid; podgląd UI
  (`tests/dev/serve.sh`) emuluje teraz tę samą obsługę CSRF.

## [0.1.0] - 2026-12-05

### Added
- Integracja z NUT v3 (nut3) przez zarządzany blok w `xnut-notify-hooks.sh` (flash i `/etc/nut`), który owija
  istniejące funkcje użytkownika; instalacja i usuwanie z UI/CLI, kopia zapasowa przed pierwszą zmianą.
- Silnik etapów: opóźnienie ONBATT, do 3 etapów (czas na baterii / % baterii / czas pracy), etap wyłączenia
  (LOWBATT, FSD, SHUTDOWN, ONBATT_SHUTDOWN, flaga LB, próg krytyczny), przywracanie po ONLINE w odwrotnej kolejności
  po okresie stabilnego zasilania.
- Sterowniki: Docker (stop/start/pause/unpause/kill --signal), libvirt (shutdown z limitem i opcjonalnym destroy,
  suspend/resume), polecenia shell (start/stop/status) – wszystkie bez powłoki, odporne na brak Dockera/libvirt.
- Lista usług chronionych z blokadą w walidacji, UI i silniku.
- Trwały stan (`state.json`) z zapisem przed i po każdej akcji; wznawianie po restarcie wtyczki/serwera.
- Proces runner uruchamiany tylko w trakcie zdarzenia, kolejka zdarzeń i blokady `flock`.
- Skrypty zdarzeń Unraid: `event/stopping` (blokujące dokończenie etapu wyłączenia) i `event/started`.
- Watchdog cron (co minutę): wykrywanie pominiętego ONBATT i naprawa hooka.
- Tryb DRY-RUN (domyślny po instalacji) i symulacja planu.
- Logowanie do syslog i pliku z rotacją, historia zdarzeń.
- Strona WebGUI (Settings → User Utilities) w stylu Dark Frosted Glass z ikonami Lucide: pulpit UPS,
  oś etapów, usługi, ochrona, ustawienia, historia i log; responsywna; API JSON z kontrolą CSRF.
- Migracje konfiguracji (`schema_version`) z kopią `config.v<N>.json`; archiwum poprzedniej paczki do rollbacku.
- Testy PHPUnit, test integracyjny na mockach, podgląd UI, powtarzalny build paczki, GitHub Actions CI.

[Unreleased]: https://github.com/alaxae1/UPS-Service-Guard/compare/v0.1.1...HEAD
[0.1.1]: https://github.com/alaxae1/UPS-Service-Guard/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/alaxae1/UPS-Service-Guard/releases/tag/v0.1.0
