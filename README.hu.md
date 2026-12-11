# OpenHDID

**Ügyfélszolgálati hívóazonosítás.** Az ügyintéző a hívó ügyfelet biztonsági kérdésekkel, PIN-kóddal, egyszeri azonosító kóddal vagy IVR-kóddal azonosítja; az ügyfél a saját azonosító adatait egy önkiszolgáló portálon kezeli; a telefonközpont és a mobilalkalmazás kiszolgálója aláírt gépi felületen kapcsolódik.

[English](README.md) · [Dokumentáció](#dokumentáció) · [Kiadások](https://github.com/adamfhun/openhdid/releases) · [Konténer-image](https://github.com/adamfhun/openhdid/pkgs/container/openhdid)

Az OpenHDID futtatásra kész konténer-image-ként jelenik meg. Ez a repó a teljes forráskódot, az image alapjául szolgáló `Dockerfile`-t, a Compose-telepítést és a friss dokumentációt tartalmazza.

## Funkciók

- **Munkatársi panel** (`/admin`): hívások vezérlőpultja élő hívósorral, ügyfélkeresés (Ctrl/Cmd+K), azonosítás kérdésekkel, PIN-nel, egyszeri azonosító kóddal vagy indokolt kézi azonosítással, nem fogadott hívások, kimutatások (HTML, XLSX), auditnapló, rendszerállapot. A menü és minden művelet a felhasználó jogosultságaihoz igazodik.
- **Ügyfélportál** (`/`): jelszó nélküli belépés e-mailes hivatkozással vagy SMS-kóddal, választható Entra ID / ADFS egyszeri bejelentkezés, biztonsági válaszok, PIN, telefonszámok, hírek. Prémium és normál szint, saját megjelenéssel.
- **Gépi felületek** (`/api/v1/...`): híváseseményeket és IVR-ellenőrzést fogad a telefonközponttól, egyszeri IVR-kódot ad a mobilalkalmazás kiszolgálójának. Partnerenkénti kulcsok, választható HMAC-aláírás visszajátszás elleni védelemmel, forgalomkorlát, OpenAPI-leírás a rendszergazdáknak.
- **Ügyféltörzs (EMD) átvétele**: munkatársi és ügyfélfiókok hitelesített XLSX/CSV-exportból, JSON API-ból vagy feltöltött fájlból. Próbafuttatás és védelem a csonka forrás ellen.
- **Üzenetküldés**: minden e-mail (Exchange webszolgáltatás vagy SMTP) és SMS (Ozeki NG) üzenetsoron megy, szerkeszthető sablonokból, státuszlistával. A titkot hordozó üzenetek törzse a küldés után törlődik.
- **Biztonságos alapbeállítások**: egyetlen belépési szabály minden belépési útra, folyamatos jogosultság-ellenőrzés, fokozódó zárolás, atomi egyszeri kódok, auditnapló, szigorú biztonsági fejlécek, kizárólag TLS 1.3.
- **Magyar és angol** felület; SMS magyarul.

## Gyors indítás

Feltételek: Linux-kiszolgáló Docker Engine 27+ és Docker Compose 2.24+ verzióval (Podman nem támogatott), a használati profil szerinti gép (kipróbálás: 2 vCPU, 8 GB RAM, 20 GB lemez; 5k profil: 4 vCPU, 10 GB, 80 GB; 10k egy gépen: 8 vCPU, 16 GB, 120 GB), egy DNS-név és hozzá TLS-tanúsítvány (teljes lánc és kulcs PEM-formátumban).

**A telepítővel (ajánlott).** Az `install.sh` megkérdezi a nyelvet és azt, mit szeretne telepíteni (kipróbálás, 5k egy gépen, 10k egy gépen, 10k két alkalmazásgéppel és infra géppel, 20k Kubernetes), a kiadás fájljait ellenőrzőösszeggel tölti le, a titkokat maga készíti, a `.env`-et és a `db.env`-et 600-as joggal írja, elindítja a vermet és ellenőrzi; minden lépésnél kimondja, mit és miért csinál, és a gépen kívüli teendőket (DNS, tűzfal, terheléselosztó, NFS) pontos parancsokkal írja ki. Rootot nem kér (a `docker` csoport tagsága elég, rootless Dockerrel is működik), csomagot nem telepít.

```sh
mkdir openhdid && cd openhdid
base=https://github.com/adamfhun/openhdid/releases/latest/download
curl -fsSL -O "$base/install.sh" -O "$base/SHA256SUMS"
sha256sum -c --ignore-missing SHA256SUMS      # install.sh: OK
chmod 755 install.sh
./install.sh                                  # nyelv, profil, kérdések, telepítés, ellenőrzés
./install.sh check                            # bármikor: teljes ellenőrzés, leletenként a teendővel
./install.sh fix                              # vezetett javítás, leletenként megerősítéssel
```

A kétgépes 10k sorrendje: előbb az infra gép (`./install.sh --profile 10k-ha --role infra`), amely egy 600-as jogú válaszfájlt ír (`openhdid-10k-answers.txt`); ezzel az A, majd a B gép (`./install.sh --answers openhdid-10k-answers.txt --role a`, illetve `--role b`); a fájl használat után mindhárom gépen törlendő. Részletek: telepítési útmutató 16. fejezet.

**Kézzel**, a telepítő nélkül:

```sh
mkdir openhdid && cd openhdid
base=https://github.com/adamfhun/openhdid/releases/latest/download
curl -fsSL -O "$base/compose.yaml"
curl -fsSL -o .env "$base/env.example"
curl -fsSL -o db.env "$base/db.env.example"
curl -fsSL -O "$base/backup.sh"
curl -fsSL --create-dirs -o profiles/5k/compose.yaml "$base/profile-5k.yaml"   # a használati profil, a .env COMPOSE_FILE sora erre mutat
chmod 600 .env db.env
chmod 755 backup.sh

# 1. Beállítások: APP_URL, jelszavak a .env és a db.env fájlban (az OPENHDID_VERSION a letöltött
#    fájlban már a kiadás száma).
# 2. A tanúsítvány és a belső CA-k mappája a saját tulajdonában (a Docker különben root tulajdonú
#    mappát hozna létre), majd az image letöltése a ghcr.io-ról (az alkalmazáskulcsot is ez készíti):
mkdir -p tls ca
docker compose pull

# 3. Új alkalmazáskulcs és Valkey-jelszó (image nélkül: echo "base64:$(openssl rand -base64 32)" és
#    openssl rand -hex 24); a két kiírt sort a .env APP_KEY és REDIS_PASSWORD sorába írja, az
#    alkalmazáskulcsot őrizze meg védett helyen is:
docker compose run --rm --no-deps web key

# 4. A saját tanúsítvány (teljes lánc) és kulcs, a konténer felhasználója (uid 82) számára olvashatóan:
cp /utvonal/fullchain.pem /utvonal/privkey.pem tls/
sudo chown 82:82 tls/*.pem && sudo chmod 400 tls/privkey.pem

# 5. Indítás: adatbázis, migrációk, web, háttérfolyamatok, ütemező.
docker compose up -d
docker compose ps

# 6. Az első rendszergazda (jelszót kér):
docker compose exec web php artisan hdid:make-admin admin@example.org --name="Rendszergazda"
```

Ezután lépjen be a `https://<kiszolgáló>/admin` címen, és folytassa az *Adminisztráció › Rendszer › Beállítások* oldalon (csomagok, elérhetőségek, arculat, belépési módok). A telepítési útmutató minden lépést leír.

**Kipróbálás** tanúsítvány és külső rendszerek nélkül: a `.env` fájlban `APP_ENV=demo`, `OPENHDID_TLS=selfsigned` és `OPENHDID_DEMO_DATA=true`. A migráció ekkor demófiókokat és hívásokat tölt be, az e-mailek és SMS-ek a naplóba kerülnek. Éles üzemben a demó módot soha ne használja.

## Működés

| Szolgáltatás | Parancs | Feladat |
|---|---|---|
| `web` | `web` | nginx (mainline, TLS 1.3) és PHP-FPM: portál, munkatársi panel, API-k |
| `worker` | `worker` | e-mail, SMS, életjel; előbb a belépési kódok elsőbbségi sora (`HDID_PRIORITY_QUEUE`) |
| `sync-worker` | `worker sync` | a panelről indított ügyféltörzs-átvétel (legfeljebb 20 perc) |
| `scheduler` | `scheduler` | az ütemező, a cron helyett; pontosan egy példány fusson |
| `migrate` | `migrate` | minden indításkor egyszer: megvárja az adatbázist, migrál |
| `mariadb` | – | beépített MariaDB LTS (`db` profil); külső kiszolgáló is használható |
| `valkey` | – | gyorsítótár, üzenetsor, zárak és korlátszámlálók, memóriakorláttal, kiszorítás nélkül (`redis` profil, alapból bekapcsolva); külső Valkey is használható |
| `valkey-sessions` | – | a munkamenetek saját Valkey-je (`redis` profil, `allkeys-lru`): egy belépőoldal-áradat a saját munkameneteit szorítja ki, nem a sort vagy a zárakat |

- **Beállítások**: a telepítési értékek környezeti változók (`.env`), az üzleti paraméterek a panelen szerkeszthetők és az adatbázisban élnek. Bármely változó fájlból is jöhet (`DB_PASSWORD_FILE=/run/secrets/db_password`), Docker- vagy Kubernetes-titokként. Módosítás után: `docker compose up -d`.
- **Naplók**: a szabványos kimenetre kerülnek, az access log tömör JSON (URL, lekérdezés és süti nélkül). Olvasás: `docker compose logs -f web`. A Compose-fájl forgatja őket (`json-file` meghajtó, Dockeren és Podmanon is); központi naplógyűjtéshez a konténermotor naplózó-meghajtója kell.
- **Rendszerállapot**: `GET /health` (az `OPENHDID_MONITORING_ALLOW` címeiről), `docker compose exec web php artisan hdid:health`, valamint a *Rendszerállapot* oldal.
- **Frissítés**: az 1.17.0-tól `./install.sh upgrade --plan-only`, majd `./install.sh upgrade`: a kiadás aláírt frissítési leírása szerint terv, jóváhagyás, ellenőrzött mentés, csere, migráció és ellenőrzés, `--status`, `--resume` és `--rollback`-kel. Az 1.16.x-ről egyszeri átvezetés, és a kézi út (mentés, új `OPENHDID_VERSION`, `docker compose pull && docker compose up -d`) lépésről lépésre: [UPGRADE.md](UPGRADE.md) (minden kiadás mellékleteként is, a verziószám már beírva).
- **Hibakeresés**: másolható diagnosztikai parancsok (állapot, proxy, jogosultság, ügyféltörzs-elérés és -belépés, tanúsítvány-lánc, egyszeri bejelentkezés, a belépés elutasításának oka): [TROUBLESHOOTING.md](TROUBLESHOOTING.md), kiadási mellékletként is.
- **Mentés és visszaállítás** egy paranccsal, root nélkül: `./backup.sh` (a `backup` almappába, időbélyeggel: adatbázis, storage kötet, beállítások, tls), `./backup.sh list`, `./backup.sh restore [név]`, `./backup.sh signout` (mindenki kiléptetése, például külső adatbázis visszaállítása után). Napi cron: `30 2 * * * /opt/openhdid/backup.sh --quiet`; a mentéseket másolja a gazdagépen kívülre, és csak olyan helyről állítson vissza, ahová illetéktelen nem írhat. Visszaállítás után mindenkinek újra be kell lépnie, a mobilalkalmazásban is.

## Konténer-image

`ghcr.io/adamfhun/openhdid`, `linux/amd64` és `linux/arm64` architektúrára.

| Címke | Jelentés |
|---|---|
| `1.2.3` | egy kiadás, soha nem íródik felül; élesben ezt (vagy a digestjét) rögzítse |
| `1.2`, `1` | az adott ág legfrissebb kiadása |
| `latest` | a legfrissebb stabil kiadás |
| `1.3.0-rc.1` | előzetes kiadás, csak a pontos címkén |

A verziózás a [Semantic Versioning](https://semver.org/lang/hu/) szabályait követi. A platform frissítése (PHP, nginx, OpenSSL, Alpine) alkalmazásváltozás nélkül új javítóverzió, így egy kiadott címke soha nem változik. A kiadási jegyzet felsorolja az összetevők verzióit.

Az image csak a futtatáshoz szükséges részeket tartalmazza:
- Alpine Linux;
- PHP-FPM a szükséges kiterjesztésekkel;
- forrásból fordított nginx a headers-more modullal;
- az alkalmazás az éles függőségeivel.

Nem privilegizált felhasználóként (uid 82) fut, csak olvasható gyökér-fájlrendszerrel. A `Dockerfile` minden alapimage-et és letöltést digesttel vagy ellenőrzőösszeggel rögzít.

Minden image aláírt, és származási (build provenance) és SBOM-igazolást hordoz. A `v` a telepített verzió (a `.env` `OPENHDID_VERSION` értéke):

```sh
v=1.17.2
gh attestation verify oci://ghcr.io/adamfhun/openhdid:$v --owner adamfhun
cosign verify ghcr.io/adamfhun/openhdid:$v \
  --certificate-identity-regexp '^https://github.com/adamfhun/openhdid/\.github/workflows/release\.yml@refs/tags/v' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com
```

Az aláírás ellenőrzéséhez cosign 3 vagy újabb kell. Az image-ek a Sigstore-csomag formátumban vannak aláírva, ezt a cosign 2 nem keresi, és „no signatures found” hibát ad.

## Használati profilok és skálázás

A telepítés három használati profil egyikére méretezhető; a profilt a `.env` választja ki, a mérete a Rendszerállapot Kapacitás kártyáján látszik (`HDID_SIZING_PROFILE`), amely a mért aktív fiókok csúcsát a profil tervezett értékéhez méri, és 80 %-nál jelez.

| Profil | Ügyfél (egyidejű portálhasználó) | Topológia | Fájl |
|---|---|---|---|
| `5k` | 5 000 (250–400) | egy kiszolgáló, 4 vCPU / 10 GB, beépített MariaDB és Valkey, 2 feldolgozó | `profiles/5k/compose.yaml` (a kiadás `profile-5k.yaml` melléklete; `COMPOSE_FILE=compose.yaml:profiles/5k/compose.yaml`) |
| `10k` | 10 000 (500–800) | két alkalmazásgép terheléselosztó mögött (magas rendelkezésre állás), külső MariaDB és Valkey, NFS a `storage` kötetnek | `profiles/10k/compose.yaml` mindkét gépen (a kiadás `profile-10k.yaml` melléklete; `COMPOSE_PROFILES=primary` csak az egyiken), vagy `kubernetes/overlays/10k` |
| `10k-single` | 10 000 (500–800) | egy nagyobb kiszolgáló, 8 vCPU / 16 GB, beépített MariaDB és Valkey, 3 feldolgozó; magas rendelkezésre állás nélkül | `profiles/10k/single.yaml` (a kiadás `profile-10k-single.yaml` melléklete; `COMPOSE_FILE=compose.yaml:profiles/10k/single.yaml`) |
| `10k` infra gép | – | a kétgépes 10k MariaDB-je, fő és munkamenet-Valkey-je egy gépen (4 vCPU / 10 GB), ha nincs saját | `profiles/10k/infra.yaml` (a kiadás `profile-10k-infra.yaml` melléklete; az `install.sh` állítja be) |
| `20k` | 20 000 (1 000–1 600) | Kubernetes: web 3–6 pod, 3 feldolgozó, menedzselt MariaDB és Valkey, RWX kötet | `kubernetes/overlays/20k` (`kubectl apply -k`) |

Minden profil 20–30 ügyintézővel számol; a munkamenet, a gyorsítótár és az üzenetsor mindhárom profilban Valkey-n fut. Két alkalmazásgép vagy Kubernetes esetén a TLS a terheléselosztón vagy az ingressen zárul le (`OPENHDID_TLS=off`, `TRUSTED_PROXIES` a terheléselosztó címe), a `storage` kötet közös, az ütemezőből pontosan egy fut, a migráció a közös Valkey zárja alatt egyszerre csak egy gépen. A terheléselosztó élő-próbája a `/up`, a felügyeleté a `/health`.

A profilok méretezését, a Kubernetes-telepítés lépéseit és a skálázás előtti mérést a telepítési útmutató és az üzemeltetési kézikönyv írja le.

## Dokumentáció

A [`docs/`](docs) mappában, magyarul, PDF-formában; minden kiadáshoz csatolva is elérhetők:

- `openhdid-telepitesi-utmutato`: telepítési útmutató (feltételek, beállítási referencia, HTTPS, adatbázis, első lépések, külső rendszerek, átvételi próbák)
- `openhdid-uzemeltetesi-kezikonyv`: üzemeltetési kézikönyv (naplók, ütemező, rendszerállapot, mentés és visszaállítás, frissítés, skálázás, biztonság)
- `felhasznaloi-kezikonyv`: felhasználói kézikönyv ügyintézőknek és rendszergazdáknak
- `gyorskezikonyv`: gyorskézikönyv a napi ügyfélszolgálati munkához (néhány oldal)

A repó gyökerében és kiadási mellékletként: `UPGRADE.md` (frissítés), `TROUBLESHOOTING.md` (hibakeresés, az `install.sh check` lelet-azonosítóival), `install.sh` (telepítő, ellenőrző és javító), `backup.sh` (mentés és visszaállítás).

## Biztonság

Az alapbeállítások az OWASP ASVS 5.0 és az OWASP Docker Security Cheat Sheet ajánlásait követik; a telepítési útmutató sorolja fel a védelmeket és a nyitott tételeket. A sérülékenységet kérjük, ne nyilvános hibajegyben, hanem a GitHub privát bejelentési felületén jelezze (**Security › Report a vulnerability**). **Támogatott verzió:** mindig csak a legutolsó kiadás. A javítás, a biztonsági javítás is, új kiadásként jön; a korábbi kiadások nem kapnak javítást, ezért a legutolsóra kell frissíteni (UPGRADE.md). A kiadott verziók változatlanul elérhetők maradnak.

## Fordítás forrásból

```sh
docker build -t openhdid:local .
```

Fejlesztéshez PHP 8.4+ (8.5-tel tesztelve), Composer 2 és Node.js LTS kell: `composer install`, `npm ci --ignore-scripts && npm run build`, `php artisan test`.

A repó minden kiadáskor a karbantartók fejlesztési repójából frissül. Hibajegyet szívesen fogadunk. A változtatások a fejlesztési repóban készülnek és a következő kiadással jelennek meg, ezért beolvasztási kérést (pull request) itt közvetlenül nem olvasztunk be.

## Licenc

Copyright © 2026 az OpenHDID szerzői.

Az OpenHDID szabad szoftver: terjeszthető és módosítható a Free Software Foundation által kiadott GNU Affero General Public License 3. vagy (választása szerint) bármely későbbi változatának feltételei szerint. Abban a reményben terjesztjük, hogy hasznos lesz, de MINDENFÉLE GARANCIA NÉLKÜL, az ELADHATÓSÁGRA vagy VALAMELY CÉLRA VALÓ ALKALMASSÁGRA vonatkozó hallgatólagos garanciát is beleértve. A részletek a [LICENSE](LICENSE) fájlban (angolul, ez a hiteles szöveg).

Ha módosított változatot üzemeltet hálózaton elérhető szolgáltatásként, a licenc szerint a felhasználóknak fel kell ajánlania annak forráskódját. Ehhez állítsa a `HDID_SOURCE_URL` értékét a közzétett forrásra; a portál és a panel erre hivatkozik. A konténer-image ezt a „Forráskód” hivatkozást a futó kiadás pontos forrására állítja (`…/tree/v<verzió>`), így a hivatkozás nyilvánosan megnevezi a futó verziót. Elrejtése `SHOW_SC=false` (a forrást ekkor más úton kell felajánlani), vagy a `HDID_SOURCE_URL` a repó gyökerére állítható.

Az OpenHDID a Laravel, Filament, Livewire, Vue, Tailwind CSS, nginx, headers-more, PHP és Alpine Linux összetevőkre épül, mindegyik a saját licence szerint; minden image SBOM-ja felsorolja az összetevőket.
