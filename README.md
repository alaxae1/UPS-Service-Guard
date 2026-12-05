<p align="center"><img src="docs/icon.png" width="96" alt="UPS Service Guard"></p>

# UPS Service Guard (`upsguard`) – wtyczka Unraid

**Wersja: 0.1.1** · licencja GPL-2.0-or-later

UPS Service Guard decyduje, które usługi działają, gdy serwer Unraid pracuje na zasilaniu z UPS-a, aż do
bezpiecznego wyłączenia przez NUT. Zatrzymuje, wstrzymuje albo wysyła sygnały do kontenerów Docker, maszyn
wirtualnych (libvirt/KVM) i własnych usług shell w maksymalnie trzech etapach. Po powrocie zasilania
przywraca to, co sama zatrzymała, w odwrotnej kolejności. Działa razem z wtyczką
**NUT v3 (`nut3`)** – [andrebrait/NUT-unRAID](https://github.com/andrebrait/NUT-unRAID).

## Spis treści
1. [Funkcje](#funkcje)
2. [Wymagania](#wymagania)
3. [Instalacja](#instalacja)
4. [Szybki start](#szybki-start)
5. [Jak to działa](#jak-to-działa)
6. [Konfiguracja NUT](#konfiguracja-nut)
7. [Przykładowa konfiguracja etapów](#przykładowa-konfiguracja-etapów)
8. [Aktualizacja i migracja danych](#aktualizacja-i-migracja-danych)
9. [Powrót do poprzedniej wersji (rollback)](#powrót-do-poprzedniej-wersji-rollback)
10. [Pliki i uprawnienia](#pliki-i-uprawnienia)
11. [Bezpieczeństwo](#bezpieczeństwo)
12. [Znane ograniczenia](#znane-ograniczenia)
13. [Założenia](#założenia)
14. [Rozwój i testy](#rozwój-i-testy)

## Funkcje

- **Opóźnienie ONBATT** (domyślnie 60 s) – krótkie zaniki są ignorowane.
- **Do 3 etapów**. Każdy ma warunki „po X s na baterii”, „bateria < Y %” i „czas pracy < Z s”
  (wystarczy dowolny z nich) oraz własną listę akcji.
- **Etap wyłączenia** – przy `LOWBATT`, `FSD`, `SHUTDOWN`, `ONBATT_SHUTDOWN`, fladze `LB` lub progu krytycznym
  zatrzymuje wszystkie usługi oznaczone „zatrzymaj przy wyłączeniu” w kolejności priorytetów i zapisuje stan,
  zanim Unraid wyłączy VM i Dockera.
- **Powrót zasilania (ONLINE)** – anuluje etapy, które jeszcze nie ruszyły, odczekuje stabilne zasilanie
  i przywraca usługi w odwrotnej kolejności.
- **Typy usług**: kontener Docker, maszyna wirtualna, własne polecenia start/stop/status.
- **Akcje**: pozostaw / zatrzymaj / wstrzymaj (pause/suspend) / wyślij sygnał (Docker).
- **Usługi chronione** (np. DNS, Home Assistant, VPN) – nigdy nie są zatrzymywane. UI ostrzega, zapis jest
  blokowany, a silnik i tak odmawia.
- **Idempotencja i odporność na restart** – każda akcja jest zapisywana na dysku przed wykonaniem i potwierdzana
  po nim. Po restarcie wtyczki lub serwera praca jest wznawiana od zapisanego stanu.
- **Tryb DRY-RUN** (domyślny po świeżej instalacji) i przycisk **„Test trybu (dry-run)”** z pełnym planem działania.
- **Watchdog** (cron co minutę) wykrywa pominięte zdarzenie ONBATT i naprawia hook w nut3.
- **Logi**: syslog (`upsguard`) i plik z rotacją, historia zdarzeń na pulpicie.
- **Interfejs WWW** w stylu Dark Frosted Glass z ikonami Lucide. Odświeża tylko dane, nie stronę, i wstrzymuje
  odpytywanie, gdy karta jest w tle. Działa na MacBooku, iPadzie, iPhonie i komputerach stacjonarnych.

## Wymagania

| Składnik | Wersja |
| --- | --- |
| Unraid | 7.0.0 lub nowszy (`min="7.0.0"`, PHP 8.x) |
| NUT v3 (`nut3`) | 2026.11.11 lub nowszy (zarządzana konfiguracja i `xnut-notify-hooks.sh`); sprawdzono z kodem 2026.11.24 |
| Docker / VM Manager | opcjonalne – brak usługi oznacza pominięcie z ostrzeżeniem, bez błędu |

> Wtyczka nut3 jest w trybie końca wsparcia autora oryginału (ogłoszenie z 16.10.2026). UPS Service Guard
> korzysta wyłącznie z udokumentowanego pliku hooków, więc działa również z forkami zachowującymi ten mechanizm.

## Instalacja

1. Zainstaluj i skonfiguruj **NUT v3** (Settings → NUT Settings), upewnij się, że NUT działa.
2. W Unraid otwórz **Plugins → Install Plugin**.
3. Wklej URL i kliknij **Install**:
   ```
   https://raw.githubusercontent.com/alaxae1/UPS-Service-Guard/main/upsguard.plg
   ```
   Repozytorium musi być **publiczne**, inaczej Unraid nie pobierze pliku. Dla repozytorium prywatnego skopiuj
   `upsguard.plg` i `packages/upsguard-0.1.1-noarch-1.txz` do `/boot/config/plugins/upsguard/`, a potem
   zainstaluj z lokalnej ścieżki `/boot/config/plugins/upsguard/upsguard.plg`.
4. Otwórz **Settings → User Utilities → UPS Service Guard**.

## Szybki start

1. **Usługi → Dodaj wykryte** – zaznacz kontenery i VM, ustaw akcję, etap i priorytet.
2. **Ochrona** – dodaj usługi, których nigdy nie wolno zatrzymać.
3. **Etapy** – ustaw warunki etapów.
4. Kliknij **Zapisz**, potem na pulpicie **Test trybu (dry-run)** i sprawdź plan.
5. W **Ustawieniach** wyłącz **Tryb DRY-RUN**, gdy plan jest poprawny. Dopiero wtedy akcje są wykonywane naprawdę.

## Jak to działa

```
NUT upsmon ──NOTIFYCMD──> /usr/sbin/nut-notify (nut3)
                               │ source /etc/nut/xnut-notify-hooks.sh
                               ▼
                  blok „upsguard” (owija funkcje użytkownika)
                               │ scripts/upsguard-hook EVENT  (szybkie, nieblokujące)
                               ▼
        kolejka /var/run/upsguard/queue.jsonl ──> runner (1 proces, flock)
                               │   odczyt UPS (upsc) co poll_interval, tylko w trakcie zdarzenia
                               ▼
        Engine: idle → opóźnienie → etap 1..3 → (wyłączenie) → przywracanie → idle
                               │   stan: /boot/config/plugins/upsguard/state.json
                               ▼
        sterowniki: Docker CLI · virsh · polecenia shell (tablice argumentów, bez powłoki)

Unraid poweroff → zatrzymanie macierzy → event/stopping (blokujący) → dokończenie etapu wyłączenia
Start serwera   → upsguard boot / event/started → przywrócenie po potwierdzeniu zasilania
cron co minutę  → upsguard watchdog (pominięte ONBATT, naprawa hooka)
```

**Punkty integracji z nut3 (ustalone z kodu nut3 2026.11.24):**

- nut3 generuje `upsmon.conf` z `NOTIFYCMD "/usr/sbin/nut-notify"`, `SHUTDOWNCMD "/sbin/poweroff"`,
  `NOTIFYFLAG … SYSLOG+EXEC` dla ONBATT, ONLINE, REPLBATT, LOWBATT, FSD, COMMBAD, COMMOK, NOCOMM, SHUTDOWN.
- `nut-notify` (i `nut-upssched-cmd` dla `EARLY_STAGE`) ładuje `/etc/nut/xnut-notify-hooks.sh` i wywołuje
  funkcję o nazwie zdarzenia **w tle** – NUT nie czeka na hook.
- Plik leży na flashu w `/boot/config/plugins/nut3/ups/xnut-notify-hooks.sh`. Instalator nut3 kopiuje go
  przez `cp -n`, więc aktualizacja nut3 go nie nadpisuje. Nadpisuje go tylko „Reset config” w nut3, a wtedy
  watchdog przywraca blok.
- `upssched.conf` (`CMDSCRIPT /usr/sbin/nut-upssched-cmd`) jest zarządzany przez nut3, gdy `ONBATTDELAY`
  lub `EARLYSTAGE` > 0. Własny `CMDSCRIPT` powodowałby konflikt, dlatego UPS Service Guard go **nie używa**.
- UPS Service Guard dopisuje na końcu pliku hooków blok między znacznikami
  `# >>> upsguard … >>>` / `# <<< upsguard <<<`. Blok nie zmienia niczego poza znacznikami, istniejące funkcje
  użytkownika nadal są wywoływane (po naszym hooku), a przed pierwszą zmianą powstaje kopia
  `xnut-notify-hooks.sh.upsguard.bak`. Aktualizowana jest kopia na flashu i kopia w `/etc/nut`, więc restart
  NUT nie jest potrzebny.

**Kolejność przed wyłączeniem.** Hooki nut3 są nieblokujące, więc samo zdarzenie nie może wstrzymać NUT.
Dlatego etap wyłączenia startuje natychmiast po `ONBATT_SHUTDOWN`/`LOWBATT`/`FSD`. Dodatkowo skrypt
zdarzenia Unraid `event/stopping`, wykonywany **synchronicznie** na początku zatrzymania macierzy (przed
`stopping_libvirt` i `stopping_docker`), czeka maksymalnie `stopping_timeout` s na dokończenie zatrzymania
w kolejności priorytetów i zapis stanu. Przy zwykłym zatrzymaniu macierzy (bez zdarzenia UPS) skrypt kończy
się natychmiast.

## Konfiguracja NUT

Ustawienia nut3, które mają znaczenie (Settings → NUT Settings):

| Ustawienie nut3 | Domyślnie | Zalecenie dla UPS Service Guard |
| --- | --- | --- |
| Shutdown Mode (`SHUTDOWN`) | `sec_timer` | `batt_level` lub `batt_timer` – wyłączenie zależne od baterii |
| `TIMEOUT` (sec_timer) | 240 s | dłuższy niż ostatni etap upsguard |
| `BATTERYLEVEL` (batt_level) | 20 % | **niższy** niż próg ostatniego etapu (np. etap 3 przy 40 %) |
| `RTVALUE` (batt_timer) | 240 s | niższy niż `runtime_below` etapów |
| `FINALDELAY` | 5 s | wystarczy; zatrzymanie gwarantuje `event/stopping` |
| On-battery alert delay (`ONBATTDELAY`) / `EARLYSTAGE` | 0 | niezależne od upsguard, mogą zostać 0 |

W Unraid (**Settings → Disk Settings → Shutdown time-out**) ustaw limit większy niż
`stopping_timeout` upsguard plus czas zatrzymania macierzy (np. 180 s przy `stopping_timeout` 120 s).
Inaczej Unraid przerwie łagodne wyłączanie.

## Przykładowa konfiguracja etapów

| Etap | Warunek | Akcje |
| --- | --- | --- |
| Opóźnienie | 60 s na baterii | brak – ignoruje mrugnięcia |
| 1 · „Komfort” | zaraz po opóźnieniu | wstrzymaj `plex`, `jellyfin`; zatrzymaj VM „Gaming” |
| 2 · „Oszczędzanie” | po 300 s **lub** bateria < 60 % | zatrzymaj `immich`, `nextcloud`, VM „Lab” |
| 3 · „Krytyczny” | bateria < 40 % **lub** czas pracy < 600 s | zatrzymaj `mariadb` (prio 900 – na końcu) |
| Wyłączenie | LOWBATT / FSD / nut3 `BATTERYLEVEL` 20 % | wszystko z „zatrzymaj przy wyłączeniu” |
| Chronione | – | `homeassistant`, `adguard`, `wireguard` |

Fragment `config.json`:

```json
{
  "schema_version": 1,
  "general": { "enabled": true, "dry_run": false, "onbatt_delay": 60, "restore_delay": 30 },
  "stages": [
    { "id": 1, "enabled": true, "name": "Komfort", "after_seconds": 0, "battery_below": 0, "runtime_below": 0 },
    { "id": 2, "enabled": true, "name": "Oszczędzanie", "after_seconds": 300, "battery_below": 60, "runtime_below": 0 },
    { "id": 3, "enabled": true, "name": "Krytyczny", "after_seconds": 0, "battery_below": 40, "runtime_below": 600 }
  ],
  "services": [
    { "type": "docker", "target": "plex", "action": "pause", "stage": 1, "priority": 10, "restore": true, "stop_on_shutdown": true },
    { "type": "vm", "target": "Gaming", "action": "stop", "stage": 1, "priority": 20, "timeout": 120, "force": true },
    { "type": "docker", "target": "mariadb", "action": "stop", "stage": 3, "priority": 900 },
    { "type": "shell", "label": "rclone backup", "action": "stop", "stage": 1,
      "cmd_stop": "/bin/bash /boot/config/plugins/upsguard/scripts/rclone-stop.sh",
      "cmd_start": "/bin/bash /boot/config/plugins/upsguard/scripts/rclone-start.sh",
      "cmd_status": "/usr/bin/pgrep -x rclone" }
  ],
  "protected": [ { "type": "docker", "target": "homeassistant" } ]
}
```

**Priorytet:** niższa liczba oznacza wcześniejsze zatrzymanie i późniejsze przywrócenie. Bazy danych
dostają wysoki priorytet, aby zatrzymywać je na końcu, a uruchamiać na początku.

## Aktualizacja i migracja danych

- **Plugins → Check for Updates → Update** albo ponowna instalacja z tym samym URL.
- Po aktualizacji odśwież stronę wtyczki w przeglądarce (na iPhonie/iPadzie zamknij i otwórz kartę), aby
  wczytać nowy skrypt strony. Pliki CSS/JS mają wersjonowane adresy, więc zwykle wystarcza zwykłe odświeżenie.
- Konfiguracja, stan, historia i logi leżą w `/boot/config/plugins/upsguard/`. Aktualizacja ich **nie usuwa**,
  a odinstalowanie też je zostawia.
- Plik konfiguracji ma `schema_version`. Przy zmianie formatu wtyczka przed migracją zapisuje oryginał jako
  `config.v<N>.json`, migruje krok po kroku (`Config::migrate`) i waliduje wynik. Każdy zapis z UI zostawia też
  `config.json.bak`.
- Uszkodzona lub nieprawidłowa konfiguracja nigdy nie jest wykonywana. Wtyczka przechodzi w stan wstrzymany
  i pokazuje błędy w UI.
- Aktualizacja w trakcie zaniku zasilania jest bezpieczna: stan jest na dysku, a `upsguard boot` wznawia obsługę.

## Powrót do poprzedniej wersji (rollback)

Przy każdej aktualizacji poprzednia paczka trafia do `/boot/config/plugins/upsguard/archive/`.

1. **Plugins → Install Plugin** i wklej URL `.plg` z tagu wersji, np.
   `https://raw.githubusercontent.com/alaxae1/UPS-Service-Guard/v0.1.0/upsguard.plg`.
   (Tag `vX.Y.Z` tworzony jest przy każdym wydaniu.)
2. Jeśli nowsza wersja zmigrowała konfigurację, przywróć kopię sprzed migracji:
   `cp /boot/config/plugins/upsguard/config.v<N>.json /boot/config/plugins/upsguard/config.json`.
3. Bez dostępu do sieci: `upgradepkg --reinstall /boot/config/plugins/upsguard/archive/upsguard-<wersja>-noarch-1.txz`,
   potem `/usr/local/emhttp/plugins/upsguard/scripts/upsguard boot`.
4. Nie klikaj „Update” w Plugins, dopóki nie chcesz wrócić do najnowszej wersji.

## Pliki i uprawnienia

| Ścieżka | Zawartość |
| --- | --- |
| `/boot/config/plugins/upsguard/config.json` | konfiguracja (0600) |
| `/boot/config/plugins/upsguard/state.json` | stan zdarzenia i lista usług zatrzymanych przez wtyczkę |
| `/boot/config/plugins/upsguard/history.jsonl` | historia zdarzeń (przycinana do `history_max`) |
| `/boot/config/plugins/upsguard/logs/upsguard.log` | log z rotacją (`log_max_kb`, `log_keep`) |
| `/boot/config/plugins/upsguard/upsguard.cron` | watchdog (włączany przez `update_cron`) |
| `/boot/config/plugins/upsguard/archive/` | poprzednia paczka do rollbacku |
| `/var/run/upsguard/` | kolejka, blokady, cache UI (RAM) |
| `/usr/local/emhttp/plugins/upsguard/` | kod wtyczki |

**Operacje wymagające roota** (oznaczone w kodzie): sterowanie Dockerem (`docker.sock`), libvirt (`virsh`),
polecenia shell, zapis na flash i do `/etc/nut`. Na Unraid WebGUI, cron, zdarzenia emhttp i hooki NUT działają
jako root i nie ma osobnego użytkownika. Wtyczka ogranicza się do `umask 077`, plików 0600/0700 i whitelist
poleceń. Nie uruchamia żadnej usługi sieciowej ani procesu w tle poza czasem zdarzenia UPS.

## Bezpieczeństwo

- Brak powłoki: wszystkie polecenia (`docker`, `virsh`, `upsc`, polecenia shell) są uruchamiane jako tablice
  argumentów przez `proc_open([...])`. Polecenia shell są dzielone na słowa bez interpretacji `$`, `;`, `|`, `` ` ``.
- Walidacja: nazwy kontenerów (reguła Dockera), nazwy VM (litery, cyfry, spacja, `._()+-`, bez wiodącego `-`),
  ścieżki programów (bezwzględne, bez `..`), liczby (zakresy), sygnały (whitelista), nazwa UPS.
- API: tylko przez zalogowany WebGUI. Zmiany wymagają POST i tokenu CSRF Unraid. Unraid sprawdza `csrf_token`
  i usuwa go z `$_POST`, dlatego strona wysyła go też jako `ug_csrf`, który `api.php` sprawdza ponownie
  (`include/Csrf.php`). Dane wyjściowe są wstawiane w UI przez `textContent`.
- Program polecenia shell nie może być zapisywalny dla grupy ani innych (poza flashem `/boot`, który nie
  przechowuje uprawnień).
- W kodzie nie ma haseł, tokenów ani kluczy.

## Znane ograniczenia

- Nie testowano na prawdziwym UPS-ie ani na prawdziwym serwerze Unraid. Testy działają na mockach `upsc`,
  `docker` i `virsh` (zob. „Rozwój i testy”).
- Zależność od mechanizmu hooków nut3 (`xnut-notify-hooks.sh`, nazwy funkcji). Zmiana tego w nut3 wymaga
  aktualizacji upsguard. Watchdog daje zabezpieczenie z opóźnieniem do 1 minuty.
- Hooki nut3 są nieblokujące. Twardą gwarancję kolejności przed wyłączeniem daje `event/stopping`, ograniczony
  przez `stopping_timeout` i Shutdown time-out Unraid.
- Akcja „sygnał” jest jednorazowa i nie ma odpowiednika przy przywracaniu.
- Usługi typu shell bez polecenia STATUS są traktowane jako „stan nieznany”. Idempotencję zapewnia wtedy
  tylko rejestr wtyczki.
- Sterowanie odbywa się tylko dla UPS-a skonfigurowanego w nut3 (lub `ups_name`). Dodatkowe UPS-y nie są
  rozróżniane.
- Historia zdarzeń jest po polsku, ale część technicznych komunikatów w logu (runner, watchdog, hook) jest po angielsku. Interfejs jest tylko po polsku.
- Interfejs sprawdzono automatycznie tylko w Chrome (silnik Blink). Safari i Firefox są obsługiwane przez
  standardowy CSS z fallbackiem `@supports`, ale nie zostały uruchomione w testach.

## Założenia

1. Unraid ≥ 7.0 i nut3 ≥ 2026.11.11 (format hooków i `nut-notify` jak w wersji 2026.11.24).
2. `COMMBAD`/`NOCOMM` same nie zatrzymują usług – brak komunikacji to nie brak prądu. Etapy czasowe działają
   dalej, jeśli zdarzenie już trwa.
3. Usługa zatrzymana przed awarią nie jest „przywracana” – wtyczka przywraca tylko to, co sama zatrzymała.
4. Etapy wykonują się zawsze kolejno. Jeśli warunek późniejszego etapu spełni się wcześniej, wcześniejsze
   etapy wykonują się najpierw.
5. Przy zatrzymaniu w etapie wyłączenia usługa wstrzymana wcześniej jest najpierw wznawiana, a potem
   zatrzymywana (Docker i libvirt nie zatrzymują wstrzymanych obiektów).
6. Po restarcie serwera w trakcie zdarzenia usługi są przywracane po potwierdzeniu zasilania sieciowego, gdy
   Docker/VM są już dostępne (opcja `restore_after_reboot`, czekanie do `restore_wait` s).
7. Świeża instalacja startuje w trybie DRY-RUN.

## Rozwój i testy

```bash
composer install                # tylko narzędzia deweloperskie (PHPUnit, PHPCS); nic z vendor/ nie trafia do paczki
vendor/bin/phpunit              # testy jednostkowe (silnik etapów, walidacja, hook, sterowniki)
tests/integration/run.sh        # test end-to-end: CLI + proces runnera + blokady na mockach upsc/docker/virsh
vendor/bin/phpcs                # PSR-12
shellcheck -x source/upsguard/usr/local/emhttp/plugins/upsguard/scripts/upsguard-hook \
  source/upsguard/usr/local/emhttp/plugins/upsguard/event/* source/upsguard/install/doinst.sh build/build.sh tests/integration/run.sh tests/mocks/*
tests/dev/serve.sh              # podgląd UI na http://127.0.0.1:8090 z danymi z mocków
build/build.sh                  # buduje packages/*.txz i aktualizuje sumy w upsguard.plg
build/build.sh --check          # CI: spójność wersji + powtarzalność paczki + sumy kontrolne
```

Stare paczki zostają w `packages/`, bo `.plg` z tagu starszej wersji pobiera paczkę z gałęzi `main`.

Wydanie: podnieś wersję w `VERSION`, `include/bootstrap.php`, `UPSGuard.page`, `upsguard.plg`, `README.md`,
dodaj wpis w `CHANGELOG.md`, uruchom `build/build.sh`, scal PR i oznacz commit tagiem `vX.Y.Z`.
