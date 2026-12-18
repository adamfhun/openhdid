# Frissítés új verzióra / Upgrading to a new version

A parancsok a telepítési mappából futnak (a példában `/opt/openhdid`), a `docker` csoport tagjaként.
Az első sor a kiadás verziószáma: a kiadás mellékleteként letöltött fájlban már az adott verzió áll.

The commands run in the installation folder (`/opt/openhdid` in the examples), as a member of the
`docker` group. The first line is the release version: in the file attached to a release it is already set.

## Magyar

### Vezetett frissítés: ./install.sh upgrade (az 1.17.0-tól)

Az 1.17.0-tól egy parancs frissít, bármely kiadott verzióról bármely későbbire, a köztes kiadások
összes teendőjével (a lenti kiadásonkénti lista a kiadás aláírt frissítési leírásából, az
`upgrade.manifest`-ből készül). Előbb a terv; a jóváhagyás nélkül semmi nem változik:

```sh
cd /opt/openhdid
./install.sh upgrade --plan-only    # a terv: kulcsok, fájlok, migrációk, leállás, kiléptetés, kézi teendők
./install.sh upgrade                # ugyanez a terv, jóváhagyás után végrehajtva
```

A futás sorrendje: a kiadás fájljai a kulcs nélküli aláírással (Sigstore) ellenőrizve; a jelölt `.env`
és fájlok külön mappában, a saját értékek érintetlenül (egy régi gyári értéket csak bájtra pontos egyezésnél
cserél); az új image induláskori ellenőrzése és valódi adatbázis- és Valkey-kapcsolat a jelölttel; a
terv és a jóváhagyás; csendesítés (szükség esetén karbantartási mód, a futó ügyféltörzs-átvétel megvárva);
ellenőrzött mentés (`backup/<időbélyeg>_frissites-<forrás>-<cél>`, az éjjeli forgatás nem törli); atomi
fájlcsere; migráció; indítás; ellenőrzés. A teendők, amelyek csak utána végezhetők, a
`.install/upgrade/<futás>/teendok.txt` fájlba is kerülnek.

Felügyelet nélkül (például változáskezelési ablakban): előbb `--plan-only`, majd
`./install.sh upgrade --answers valaszok.txt --yes --plan-hash <a terv lenyomata>`. A döntések és a
nyugtázások a válaszfájlba kerülnek (`UPGRADE_<ID>=<választás>`, `UPGRADE_ACK_<ID>=yes`, 600-as jog);
a terv kiírja, melyik hiányzik. Más tervhez a futás 3-as kóddal, változtatás nélkül megáll.

Megszakadt vagy visszavonandó frissítés: `./install.sh upgrade --status` megmondja, hol tart, a
`--resume` folytatja, a `--rollback` visszalép. A migráció után a visszalépés a mentésből állít
vissza: a mentés óta keletkezett adat elveszik, és mindenki egyszer kilép. Az adatbázis- és a
Valkey-image visszalépéskor sem lesz régebbi (a régebbi Valkey nem olvassa az újabb adatfájlt).

Hálózat: a mellékletek a `github.com` és az `objects.githubusercontent.com` felől jönnek (a héj
`https_proxy`-ján át), az image-ek a `ghcr.io`-ról (a Docker-démon proxyján), az aláírás ellenőrzése
a `tuf-repo-cdn.sigstore.dev`, a `rekor.sigstore.dev` és a `fulcio.sigstore.dev` felé megy (a héj
`HTTPS_PROXY`-ján át). Kilépési kódok: 0 kész, 1 elutasítva (semmi nem változott), 2 egy változtatás
után megállt (`--status`), 3 más a terv, 5 kézi teendő kell előtte.

A két alkalmazásgépes 10k, az infra gép és a Kubernetes vezetett frissítése az 1.18.0-ban érkezik; addig
a parancs a gépre szabott teendőlistát írja ki (`.install/upgrade/utmutato-<forrás>-<cél>.txt`), és a
lenti kézi lépések érvényesek.

#### Egyszeri átvezetés 1.16.x-es vagy régebbi telepítésről

A régi telepítő még nem ismeri az `upgrade` parancsot: a cél telepítőjét egy üres ideiglenes mappába
kell letölteni, az aláírását és a lenyomatát ellenőrizni, és onnan a telepítés mappájára indítani:

```sh
v=1.17.3
w=$(mktemp -d) && cd "$w"
base=https://github.com/adamfhun/openhdid/releases/download/v$v
curl -fsSL -O "$base/install.sh" -O "$base/SHA256SUMS" -O "$base/SHA256SUMS.sigstore.json"
chmod 755 "$w" && chmod 644 ./*
docker run --rm --read-only --tmpfs /tmp -e HOME=/tmp -e HTTPS_PROXY -e NO_PROXY -v "$w:/w:ro" \
  ghcr.io/sigstore/cosign/cosign:v3.1.6@sha256:7d08ec40d6f6fd9ced81a498c367ee6d4dd90d73218f58a791f78661bdbef769 \
  verify-blob --bundle /w/SHA256SUMS.sigstore.json \
  --certificate-identity "https://github.com/adamfhun/openhdid/.github/workflows/release.yml@refs/tags/v$v" \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com /w/SHA256SUMS
grep ' install.sh$' SHA256SUMS | sha256sum -c -        # macOS: shasum -a 256 -c
bash install.sh upgrade --install-dir /opt/openhdid --version $v
```

Az `install.sh` a fájlcserénél kerül a telepítés mappájába; a régi a `.install/upgrade/<futás>/before/`
mappában marad. Utána a következő frissítés már `./install.sh upgrade`.

### Kézi frissítés (tartalék)

Az alábbi lépések a vezetett frissítés nélküli út: 1.16.x-ig minden telepítésen, és az 1.18.0-ig a két
alkalmazásgépes 10k-ban, az infra gépen és a Kubernetesen.

### 1. Előkészítés

```sh
v=1.17.3
cd /opt/openhdid
base=https://github.com/adamfhun/openhdid/releases/download/v$v
```

Olvassa el a kiadási jegyzetet: `https://github.com/adamfhun/openhdid/releases/tag/v$v`.

### 2. Mentés

```sh
./backup.sh
./backup.sh list
```

Ha még nincs `backup.sh` (az 1.4.1 előtti telepítéseken), előbb töltse le, ugyanezzel a verzióval:

```sh
curl -fsSL -O "$base/backup.sh" && chmod 755 backup.sh
```

### 3. Az új kiadás fájljai, ellenőrzőösszeggel

A `.env`, a `db.env` és a `compose.override.yaml` nem cserélődik, azok a saját beállítások. A használati
profil fájlja a kiadás része: a `.env` `COMPOSE_FILE` sora mutat rá, az 5k profilnál a `profile-5k.yaml`
melléklet a `profiles/5k/compose.yaml` helyre kerül (a 10k profilnál a `profile-10k.yaml` a
`profiles/10k/compose.yaml` helyre, mindkét gépen; a 10k egy gépen a `profile-10k-single.yaml` a
`profiles/10k/single.yaml` helyre; az infra gépen a `profile-10k-infra.yaml` a `profiles/10k/infra.yaml` helyre).
Az `install.sh` (a telepítő, ellenőrző és javító) is a kiadás része, 1.15.0 óta melléklet.

```sh
curl -fsSL -O "$base/compose.yaml" -O "$base/backup.sh" -O "$base/install.sh" -O "$base/SHA256SUMS" -O "$base/profile-5k.yaml"
curl -fsSL -o env.example "$base/env.example"
sha256sum -c --ignore-missing SHA256SUMS
chmod 755 backup.sh install.sh
mkdir -p profiles/5k && mv profile-5k.yaml profiles/5k/compose.yaml
```

Az ellenőrzés minden fájlra `OK`-t ad. A profilfájl nélkül minden `docker compose` parancs a
`compose file "profiles/5k/compose.yaml" set by COMPOSE_FILE environment variable is invalid` hibával áll meg
(TROUBLESHOOTING.md 15. fejezet); a hiányzó profilfájlt az `./install.sh fix --only FILES-04` is letölti,
ellenőrzőösszeggel.

### 4. Új telepítési kulcsok

Az új `env.example` azon kulcsai, amelyek a `.env`-ből hiányoznak. Üres kimenet: nincs új kulcs.
Az új kulcsoknak alapértékük van; csak akkor kell felvenni őket, ha a kiadási jegyzet vagy az igény ezt kéri.

```sh
comm -13 <(grep -oE '^[A-Z0-9_]+' .env | sort -u) <(grep -oE '^[A-Z0-9_]+' env.example | sort -u)
```

Ugyanezt a telepítő is megmondja: az `./install.sh check` `ENV-01` lelete a hiányzó, az `ENV-02` a megszűnt
kulcsokat sorolja fel, az `./install.sh fix --only ENV-01,ENV-02` pedig a hiányzókat a kommentjeikkel és
alapértékükkel a `.env` végére fűzi, a megszűnteket kikommentezi (törölni nem töröl), előtte a `.env`-et
`.env.bak-<időbélyeg>` néven menti.

Az 1.7.0 előtti telepítésen a `COMPOSE_FILE` jelenik meg újként: felvétele
(`COMPOSE_FILE=compose.yaml:profiles/5k/compose.yaml`) a használati profilt kapcsolja be, és a 3. lépés
profilfájlja kell hozzá. A kulcs nélkül a telepítés a `compose.yaml` alapértékeivel fut tovább (egy feldolgozó,
az image PHP-FPM-alapértékei), és a Rendszerállapot Kapacitás kártyája nem mutat profilt.

Az 1.13.1-ről vagy régebbiről frissítve a 3. lépés új `compose.yaml`-je kötelező: a `worker` az elsőbbségi
sort (`HDID_PRIORITY_QUEUE=priority`) is hallgatja, új a `valkey-sessions` szolgáltatás (a munkamenetek saját
Valkey-je), és minden szolgáltatás memóriaplafont kap. A régi `compose.yaml` (`command: [worker, default]`)
mellett a `HDID_PRIORITY_QUEUE=priority` sorral a belépési kódok nem mennek ki: ilyenkor a kulcs maradjon üres.
A beépített Valkey-nél (`REDIS_HOST=valkey`) a munkamenet-Valkey a `docker compose up -d`-vel magától indul;
külső Valkey-nél előbb egy második, `maxmemory-policy allkeys-lru` politikájú példány kell, a címe a
`REDIS_SESSION_HOST`, `REDIS_SESSION_PORT`, `REDIS_SESSION_PASSWORD` és `REDIS_SESSION_DB` sorba kerül (addig a
munkamenetek a fő Valkey-ben maradnak, a Munkamenet-tár kártya sárga), a fő példányon pedig a `noeviction`
kötelező. A munkamenetek áthelyezése egyszer mindenkit kiléptet. Ellenőrizze a fő Valkey memóriáját is:
a beépített 256mb-os korláttal indul; ha most többet használ, előbb emelje az `OPENHDID_VALKEY_MAXMEMORY` és az
`OPENHDID_VALKEY_MEM_LIMIT` értékét:

```sh
REDISCLI_AUTH="$(docker compose exec -T web php -r 'echo getenv("REDIS_PASSWORD");')" docker compose exec -T -e REDISCLI_AUTH valkey valkey-cli INFO memory | grep -E 'used_memory_human|maxmemory_human'
```

A jelszót a `web` konténer adja, és környezeti változón át jut a `valkey-cli`-hez (a gazdagép héjában nincs
`REDIS_PASSWORD`, parancssori argumentumba pedig nem kerül); jelszó nélküli Valkey-nél a `REDISCLI_AUTH=…`
előtag elmarad.

#### Régi, adatbázisos alapértékű telepítés

Egy régebbi `env.example`-ből készült telepítés a munkameneteket, a gyorsítótárat és a sort az adatbázisban
tartja, miközben a beépített Valkey fut, gyakran jelszó nélkül. Felismerés:

```sh
grep -E '^(SESSION_DRIVER|CACHE_STORE|QUEUE_CONNECTION)=' .env
```

Ha valamelyik `database`, az átállás a frissítés után ajánlott: `./install.sh fix --only ENV-07`. A javító
lépésenként kimondja, mit tesz, és megerősítést kér: a `.env` mentése, `docker compose stop web scheduler` (új
feladat ne kerüljön a régi sorba), a régi sor kiürülésének megvárása
(`docker compose exec worker php artisan queue:monitor database:priority,database:default,database:sync`, amíg
mindhárom 0), csak ezután a `REDIS_PASSWORD` (ha üres), a `redis` compose-profil és a három kulcs `redis`
értéke, végül `docker compose up -d`. Egyszer mindenki kilép, a gyorsítótár egyszer üres; a `failed_jobs` tábla
és a panel Üzenetsorok oldala megmarad, adat nem törlődik. Megszakításkor a `.env` változatlan, a web és az
ütemező újraindul. Kézzel ugyanez: TROUBLESHOOTING.md 21. fejezet.

A kiadás többi teendője (STARTTLS, kéréskorlát, szerepkörök ellenőrzése, Kubernetes NetworkPolicy, demóadat
élesben) a CHANGELOG „Frissítés előtt” részében áll.

Az 1.15.0-ról vagy korábbiról az 1.15.1-re vagy újabbra frissítés egyszer mindenkit kiléptet (a korábbi „emlékezz rám” sütik sem léptetnek be), a
korlátszámlálók nulláról indulnak, és az 5. lépés a beépített `mariadb` konténert is újra létrehozza (`--local-infile=0`,
néhány másodperc adatbázis-kiesés). Ezután az `APP_URL` vagy az `APP_KEY` minden cseréje ugyanígy mindenkit
kiléptet. Élesben, EWS-levelezésnél `EWS_VERIFY_TLS=false` mellett az új image nem indul: a 3. lépés után az
`./install.sh check` ezt `ENV-06` lelettel előre jelzi (TROUBLESHOOTING.md 10. fejezet).

### 5. Frissítés

```sh
sed -i "s/^OPENHDID_VERSION=.*/OPENHDID_VERSION=$v/" .env
docker compose pull
docker compose up -d
docker compose ps
```

A `migrate` lefut és kilép, utána a többi szolgáltatás az új image-dzsel indul újra; egy webpéldánynál
ez néhány másodperc kiesés.

### 6. Ellenőrzés

```sh
./install.sh check
docker compose exec web php artisan hdid:health
```

Az `install.sh check` kilépési kódja 0 (rendben), 1 (figyelmeztetés) vagy 2 (hiba); minden lelethez az okot,
a pontos teendőt és a TROUBLESHOOTING.md fejezetét adja. A javítható leleteket az `./install.sh fix` vezetetten,
egyenként megerősítve javítja (a `.env` mentésével, a kommentek megtartásával): a frissítés utáni hiányzó és
megszűnt kulcsokat, a régi, adatbázisos alapértékeket, a beragadt ütemező-zárat (`SCHED-01`), a hiányzó
profilfájlt. A panelen a Rendszerállapot fejlécében az új verzió áll.

### Visszalépés

Ha a kiadási jegyzet szerint nem volt migráció, elég a régi verziót visszaírni:

```sh
sed -i "s/^OPENHDID_VERSION=.*/OPENHDID_VERSION=<régi verzió>/" .env
docker compose up -d
```

Migrációval a frissítés előtti mentés kell; ez a régi verziót is visszaállítja és elindítja:

```sh
./backup.sh list
./backup.sh restore <a frissítés előtti mentés neve>
```

A kiléptetést ilyenkor a visszaállított régi verzió parancsa végzi: az 1.15.0 és a korábbi kiadások a Valkey
munkamenet- és gyorsítótár-adatbázisát még `FLUSHDB`-vel ürítik, a várakozó sorfeladatokkal együtt (a ki nem
küldött üzeneteket az ütemező legfeljebb öt percen belül újra sorba állítja). Az 1.15.1-től a parancs csak a
telepítés kulcselőtagja alatti kulcsokat törli, a sor megmarad.

### Két alkalmazásgép (10k profil)

A két gép (A: elsődleges, `COMPOSE_PROFILES=primary`, ütemező és ügyféltörzs-feldolgozó; B: másodlagos) ugyanazt
a külső MariaDB-t, a két külső Valkey-t és az NFS-en közös `storage` kötetet használja. Előbb mindkét gépen az
1. lépés, utána ebben a sorrendben.

**1.15.0-ról vagy korábbiról az 1.15.1-re vagy újabbra a két gép egy karbantartási ablakban frissül** (nem gördülően): a zárak és a korlátszámlálók neve a
telepítésazonosítót viseli, a munkamenetek a telepítéshez kötöttek, így a régi és az új kiadás nem futhat együtt.
A 3. lépés előtt mindkét gépen `docker compose stop web worker` (az A gépen a `sync-worker` és a `scheduler` is), és
egyik gép sem kap forgalmat, amíg mindkettő frissült. A frissítés egyszer mindenkit kiléptet, a korábbi
„emlékezz rám” sütik sem léptetnek be; a két gép `APP_URL`-je pontosan egyezzen.

0. **Infra gép (csak ha a kétgépes profil infra gépét használja, és a kiadás a `profile-10k-infra.yaml`-t vagy a
   MariaDB- és Valkey-image digestjét megváltoztatta; a kiadási jegyzet „Frissítés előtt” része mondja).** A mentés
   a MariaDB-konténeren belül készül, utána a fájl cseréje, a változott szolgáltatások újralétrehozása (a
   `configs.content` változása is csak így hat) és ellenőrzés. Mindkét alkalmazásgép rövid ideig nem éri el az
   adatbázist és a Valkey-t, ezért a B és az A gép frissítése közvetlenül utána jön.

   ```sh
   docker compose exec -T mariadb sh -c 'MYSQL_PWD="$DB_PASSWORD" exec mariadb-dump -u"$DB_USERNAME" --single-transaction --no-tablespaces --default-character-set=utf8mb4 "$MARIADB_DATABASE"' | gzip > openhdid-infra-$(date +%F).sql.gz
   curl -fsSL -O "$base/profile-10k-infra.yaml" -O "$base/install.sh" -O "$base/SHA256SUMS"
   sha256sum -c --ignore-missing SHA256SUMS
   chmod 755 install.sh
   mv profile-10k-infra.yaml profiles/10k/infra.yaml
   docker compose pull
   docker compose up -d --wait --force-recreate mariadb valkey valkey-sessions
   ./install.sh check
   ```

1. **Mentés a fájlok cseréje és a migráció előtt.** A `backup.sh` külső adatbázist nem ment (az `info.txt` `database=external` sora
   jelzi): a MariaDB-t a kiszolgáló saját eszközével kell menteni, a `storage` kötetet az NFS-kiszolgálón, a
   `.env`-et, a `db.env`-et és a `tls` mappát mindkét gépen (a `./backup.sh` mindkét gépen futtatható, ezeket
   menti; a `storage`-ot kétszer menti, ez nem árt).

   ```sh
   mariadb-dump --single-transaction -h <adatbázis> -u <migrációs fiók> -p <adatbázis neve> | gzip > openhdid-$(date +%F).sql.gz
   ./backup.sh
   ```
2. **Az új fájlok és kulcsok mindkét gépen:** a 3. lépés (a profilfájl itt a `profile-10k.yaml`) és a 4. lépés.
   A `REDIS_SESSION_*` sorok (a munkamenet-Valkey) mindkét gép `.env`-jében azonosak, és a B gép frissítése
   előtt kerülnek be; a frissítés egyszer mindenkit kiléptet. Külső Valkey-n a Valkey / Redis kártya sárga, amíg
   a `REDIS_PREFIX` az alapérték: az előtagot ne gördülő frissítés közben cserélje, hanem mindkét gépen egyszerre,
   leállított `web` és `worker` mellett, üres sorral, mert eltérő előtaggal a két gép sora, zárai és munkamenetei
   szétválnak.

   ```sh
   curl -fsSL -O "$base/compose.yaml" -O "$base/backup.sh" -O "$base/install.sh" -O "$base/SHA256SUMS" -O "$base/profile-10k.yaml"
   curl -fsSL -o env.example "$base/env.example"
   sha256sum -c --ignore-missing SHA256SUMS
   chmod 755 backup.sh install.sh
   mkdir -p profiles/10k && mv profile-10k.yaml profiles/10k/compose.yaml
   ```

3. **B gép:** az 5. lépés (`OPENHDID_VERSION`, `docker compose pull`, `docker compose up -d`). Itt fut a
   `migrate`: az új migrációk a közös Valkey zárja alatt egyszer futnak le, utána a `web` és a `worker` az új
   image-dzsel indul. Ellenőrzés a B gépen: `docker compose ps` és a 6. lépés; a terheléselosztó élő-próbája
   (`/up`) zöld.
4. **A gép:** ugyanez. A `migrate` itt már nem talál teendőt; a `web`, a `worker`, a `sync-worker` és az
   ütemező az új image-dzsel indul.
5. **Ellenőrzés mindkét gépen:** `./install.sh check` (a B gépen ütemező és ügyféltörzs-feldolgozó nem futhat: `SVC-05`), `docker compose ps`, `hdid:health`; a Rendszerállapot fejlécében az új verzió.

**A két verzió együttfutása.** A 3. és a 4. lépés között az A gép régi verziója az új sémán fut. Ez akkor
megengedett, ha a kiadási jegyzet „Frissítés előtt” része nem mond mást (a migrációk bővítők: új tábla, oszlop,
index). Ha a jegyzet egyidejű átállást kér, előbb mindkét gépen `docker compose stop web worker`, aztán a B gép,
majd az A gép frissítése, és csak utána kap forgalmat bármelyik.

**Visszalépés.** Migráció nélkül: a régi `OPENHDID_VERSION` vissza, `docker compose up -d`, előbb az A, aztán a
B gépen. Migrációval: mindkét gépen `docker compose stop`; az adatbázis visszaállítása a frissítés előtti
mentésből a kiszolgáló eszközével; a régi `OPENHDID_VERSION` vissza mindkét gépen; az A gépen
`./backup.sh signout` (mindenki kilép, hogy a mentés óta visszavont belépések ne éledjenek újra; a régi kiadás
parancsa a közös Valkey munkamenet- és gyorsítótár-adatbázisát még `FLUSHDB`-vel üríti, a várakozó
sorfeladatokkal együtt), végül `docker compose up -d` az A, majd a B gépen. A mentés óta keletkezett adat elvész.

### Kubernetes (20k profil)

A manifesztek nem kiadási mellékletek: a kiadás címkéjéből jönnek, és abban a `base/kustomization.yaml`
`newTag` sora már a kiadás verziója. Előbb mentés: az adatbázis pillanatképe a menedzselt szolgáltatás eszközével
(erre épül a visszalépés). Az új verzió `.env`-kulcsai a `openhdid-env` Secretbe kerülnek (a 4. lépés listája
szerint), utána:

```sh
git clone --depth 1 --branch "v$v" https://github.com/adamfhun/openhdid.git "openhdid-$v"
cd "openhdid-$v"
kubectl -n openhdid create secret generic openhdid-env --from-env-file=/opt/openhdid/.env --dry-run=client -o yaml | kubectl apply -f -
kubectl -n openhdid delete job openhdid-migrate --ignore-not-found
kubectl kustomize kubernetes/overlays/20k | kubectl apply -l app.kubernetes.io/component=migrate -f -
kubectl -n openhdid wait --for=condition=complete job/openhdid-migrate --timeout=600s
kubectl apply -k kubernetes/overlays/20k
kubectl -n openhdid rollout status deploy/openhdid-web --timeout=600s
```

Előbb a migrációs Job fut le (a migrációs fiókkal, a közös Valkey zárja alatt), csak utána cseréli a teljes
`apply` a podokat: a webet gördülő frissítéssel (`maxUnavailable: 0`), az ütemezőt és az ügyféltörzs-feldolgozót
`Recreate` stratégiával. A 10k overlaynél a `kubernetes/overlays/10k` mappa. Ellenőrzés: `kubectl -n openhdid get
pods`, `kubectl -n openhdid exec deploy/openhdid-web -- php artisan hdid:health`; a Rendszerállapot fejlécében az
új verzió.

Az 1.15.0-ról vagy korábbiról az 1.15.1-re vagy újabbra frissítésnél a gördülő csere perceiben a régi és az új podok együtt futnak: a két verzió zárai nem zárják ki
egymást, és a régi podon ekkor létrejött munkamenetet az új pod még egyszer kilépteti. Forgalmon kívüli időben
frissítsen; teljesen elkerülhető, ha a migrációs Job előtt leállítja a podokat
(`kubectl -n openhdid scale deploy --all --replicas=0`), ekkor a teljes `apply` végéig kiesés van.

**Visszalépés.** Migráció nélkül: `kubectl -n openhdid rollout undo deploy/openhdid-web deploy/openhdid-worker
deploy/openhdid-sync-worker deploy/openhdid-scheduler`. Migrációval a `rollout undo` nem elég (a régi verzió az új
sémán futna): a podok leállítása (`kubectl -n openhdid scale deploy --all --replicas=0`), az adatbázis
visszaállítása a frissítés előtti mentésből a menedzselt szolgáltatás eszközével, mindenki kiléptetése, még a podok
indítása előtt, az alkalmazás saját parancsával egy egyszeri podban (a régi kiadás image-ével; ugyanaz, amit a
`backup.sh` hív: növeli minden fiók munkamenet-korszakát, törli a tokeneket, érvényteleníti az élő kódokat; a régi
kiadás parancsa a két Valkey munkamenet- és gyorsítótár-adatbázisát még `FLUSHDB`-vel üríti, a várakozó
sorfeladatokkal együtt, az 1.15.1-től a parancs csak a telepítés kulcselőtagja alatti kulcsokat törli; a végén
kiírja, mi történt):

```sh
kubectl -n openhdid run openhdid-signout --rm -i --restart=Never \
  --image=ghcr.io/adamfhun/openhdid:<régi verzió> \
  --overrides='{"apiVersion":"v1","spec":{"automountServiceAccountToken":false,
    "securityContext":{"runAsNonRoot":true,"runAsUser":82,"runAsGroup":82,"seccompProfile":{"type":"RuntimeDefault"}},
    "containers":[{"name":"openhdid-signout","image":"ghcr.io/adamfhun/openhdid:<régi verzió>",
      "args":["artisan","hdid:sign-out-all","--force","--reason=backup_restore"],
      "envFrom":[{"secretRef":{"name":"openhdid-env"}},{"secretRef":{"name":"openhdid-db-env"}}],
      "securityContext":{"allowPrivilegeEscalation":false,"capabilities":{"drop":["ALL"]}},
      "volumeMounts":[{"name":"tmp","mountPath":"/tmp"}]}],
    "volumes":[{"name":"tmp","emptyDir":{"medium":"Memory","sizeLimit":"64Mi"}}]}}'
```

Végül a régi verzió manifesztjei a régi címkéből (a befejezett migrációs Job képe nem cserélhető, ezért előbb
törölni kell):

```sh
kubectl -n openhdid delete job openhdid-migrate --ignore-not-found
kubectl apply -k kubernetes/overlays/20k      # a régi címke klónjában
```

### Ha valami elakad

- A `pull` időtúllépéssel áll meg, de a gépről a `curl` eléri a ghcr.io-t: a Docker-démonnak külön proxybeállítás kell (üzemeltetési kézikönyv 6. fejezet).
- `permission denied … docker.sock`: a felhasználó nincs a `docker` csoportban, vagy a tagság új bejelentkezésig nem él.
- Egy szolgáltatás újraindulgat: `docker compose logs --tail=50 <szolgáltatás>`; az `openhdid: ERROR:` sor megnevezi az okot.
- `compose file "profiles/5k/compose.yaml" set by COMPOSE_FILE environment variable is invalid`: a `.env` `COMPOSE_FILE` sora olyan profilfájlra mutat, amely nincs letöltve; a 3. lépés tölti le (TROUBLESHOOTING.md 15. fejezet). A futó konténereket a hiba nem érinti.
- A `migrate` 64-es kóddal megáll, „demo data” hibával: éles környezetben demóadat van az adatbázisban (TROUBLESHOOTING.md 16. fejezet).
- Minden oldal 400 „Ismeretlen kiszolgálónév”, vagy sok 429/503 válasz: TROUBLESHOOTING.md 17. és 18. fejezet.
- A levelek nem mennek ki, a Levelezés kártya piros „TLS required” hibával: az SMTP-kiszolgáló nem kínál STARTTLS-t (TROUBLESHOOTING.md 19. fejezet).
- Egy ütemezett feladat (például az ügyféltörzs tokenjének frissítése) a frissítés óta nem fut: a futás közben leállt ütemező zárja maradt meg; `./install.sh fix --only SCHED-01`, kézzel `docker compose exec scheduler php artisan schedule:clear-cache` (TROUBLESHOOTING.md 22. fejezet).
- Bármi más: `./install.sh check`; hibabejelentéshez `./install.sh report` (kitakart csomag a gépen, sehová nem tölt fel).

### Kiadásonkénti teendők (a frissítési leírásból)

A vezetett frissítés ezeket a teendőket hajtja végre vagy kéri; kézi frissítésnél az átugrott kiadások
pontjai is érvényesek. A lista generált (`./install.sh upgrade doc --lang hu`), kézzel ne szerkessze.

<!-- install.sh upgrade doc --lang hu -->
#### 1.17.3 (2026-12-18)

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: igen
- Az Exchange Windows-hitelesítése (EWS_AUTH=ntlm) az alkalmazás saját NTLMv2-jével megy, az image az Alpine libcurl-jét használja; a beállítás nem változik.
- Utána: Küldjön próbalevelet: docker compose exec web php artisan hdid:test-mail <cím> --now; „was refused” vagy „not kept open” esetén a TROUBLESHOOTING.md 13. fejezete mondja, mit nézzen.
- A(z) mariadb image-e változik: a konténer újra létrejön
- Migráció: 0

#### 1.17.2 (2026-12-11)

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: igen
- A(z) valkey image-e változik: a konténer újra létrejön
- A(z) valkey-sessions image-e változik: a konténer újra létrejön
- Migráció: 0

#### 1.17.1 (2026-12-08)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.17.0 (2026-12-07)

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: igen
- Az image új parancsai a vezetett frissítéshez: check-connect (adatbázis és Valkey a jelölt beállításokkal) és upgrade-eval (a jelölt Compose-beállítás); a migrate szerep frissítés közben csak a frissítő hívására fut.
- Az 1.17.0-tól az ./install.sh upgrade vezeti a frissítést (terv, jóváhagyás, ellenőrzött mentés, csere, migráció, ellenőrzés, visszalépés); a compose.yaml env_file sorai változóból jönnek, a worker, a sync-worker és az ütemező leállítási türelmi időt kap.
- A(z) mariadb image-e változik: a konténer újra létrejön
- A(z) valkey image-e változik: a konténer újra létrejön
- A(z) valkey-sessions image-e változik: a konténer újra létrejön
- Migráció: 0

#### 1.16.3 (2026-12-02)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.16.2 (2026-11-30)

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: igen
- A(z) mariadb image-e változik: a konténer újra létrejön
- A(z) valkey image-e változik: a konténer újra létrejön
- A(z) valkey-sessions image-e változik: a konténer újra létrejön
- Migráció: 0

#### 1.16.1 (2026-11-23)

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: igen
- A(z) mariadb image-e változik: a konténer újra létrejön
- A(z) valkey image-e változik: a konténer újra létrejön
- A(z) valkey-sessions image-e változik: a konténer újra létrejön
- A Valkey 9.2 új formátumban írja az adatfájlját, amelyet a régebbi Valkey nem olvas: a visszalépés a Valkey-image-et nem állítja vissza.
- Migráció: 0

#### 1.16.0 (2026-11-19)

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: nem, egy karbantartási ablakban
- A(z) valkey image-e változik: a konténer újra létrejön
- A(z) valkey-sessions image-e változik: a konténer újra létrejön
- Utána: Az ügyintézők a PIN-beállító ablakban már nem látják a PIN-t; ha személyesen szokták megmondani, kapcsolja be a PIN mutatását a beállításokban. „Egyedi PIN-ek” mellett a legrövidebb PIN legalább 6.
- Új kulcs: `HDID_ERROR_MAIL_TO`, `HDID_ERROR_MAIL_STATUSES`
- Migráció: 2

#### 1.15.5 (2026-11-18)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: nem, egy karbantartási ablakban
- A SESSION_SECURE_COOKIE, a SESSION_HTTP_ONLY, a HDID_CSP_ENABLED, a HDID_SSO_REQUIRE_SUBJECT és a CLIENT_LOGIN_REQUIRE_EMD üres sora ezentúl a bekapcsolt védelmet jelenti; kikapcsolni csak a kifejezett false kapcsolja.
- Előtte: Élesben SESSION_HTTP_ONLY=false mellett a konténer nem indul: törölje a sort (vagy írja true-ra).
- Migráció: 4

#### 1.15.4 (2026-11-12)

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: igen
- A(z) mariadb image-e változik: a konténer újra létrejön
- Migráció: 0

#### 1.15.3 (2026-11-09)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.15.2 (2026-11-04)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.15.1 (2026-11-03) – címke kiadás nélkül, célnak nem választható

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: nem, egy karbantartási ablakban
- Kiléptetés: A munkamenetek, a második lépés és az „emlékezz rám” süti a telepítéshez kötött: mindenki egyszer kilép, és a korlátszámlálók nulláról indulnak.
- A(z) mariadb image-e változik: a konténer újra létrejön
- A(z) valkey image-e változik: a konténer újra létrejön
- A(z) valkey-sessions image-e változik: a konténer újra létrejön
- A kiléptetés és a visszaállítás a Valkey-ből csak a telepítés előtagja alatti kulcsokat törli (SCAN, UNLINK vagy DEL), FLUSHDB nélkül: a várakozó sorfeladatok megmaradnak.
- Előtte: A külső Valkey alkalmazás-felhasználójának a SCAN és az UNLINK (vagy a DEL) parancs kell; a FLUSHDB már nem.
- Előtte: Élesben EWS_VERIFY_TLS=false mellett a konténer nem indul: a belső CA-t tegye a ca mappába, és törölje a sort (vagy írja true-ra).
- Az üres EWS_VERIFY_TLS sor ezentúl bekapcsolt tanúsítvány-ellenőrzést jelent; kikapcsolni csak a kifejezett false kapcsolja.
- Utána: A testreszabott belépési levélsablont nézze át: a hivatkozás a törzsben maradjon, a tárgyban nem lehet.
- Migráció: 5

#### 1.15.0 (2026-10-26)

- Leállás: az ütemező a frissítés idejére leáll; a két alkalmazásgép gördülően frissíthető: igen
- Az ütemező régi zárjai leállított ütemező mellett törlődnek
- Az ütemezett feladatok zárja a futási időhöz igazodik; a frissítés a régi, 24 órás zárat leállított ütemező mellett törli.
- Munkamenet, gyorsítótár és sor még az adatbázisban: átállás most (leállással, egyszeri kiléptetéssel) vagy később a fix --only ENV-07 paranccsal.
- Munkamenet, gyorsítótár és sor még az adatbázisban: átállás most (leállással, egyszeri kiléptetéssel) vagy később a fix --only ENV-07 paranccsal. (döntés a tervben)
- Utána: A korábbi valkey-cli példák hibásak voltak (a jelszó a gazdagép héjából, argumentumként): helyesen REDISCLI_AUTH a web konténerből (TROUBLESHOOTING.md).
- Migráció: 0

#### 1.14.1 (2026-10-26)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.14.0 (2026-10-26)

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: nem, egy karbantartási ablakban
- Kiléptetés: A munkamenetek a külön munkamenet-Valkey-be kerülnek: mindenki egyszer kilép.
- Új szolgáltatás: valkey-sessions
- Minden szolgáltatás újra létrejön
- `OPENHDID_NGINX_WORKERS`: a régi gyári érték (auto) cseréje, csak pontos egyezésnél
- Az nginx kéréskorlátot (20/s, löket 100, 16 egyidejű kapcsolat) és kiszolgálónév-szűrést kap (APP_URL, OPENHDID_EXTRA_HOSTS); minden szolgáltatásnak memóriaplafonja van.
- SMTP-n a STARTTLS kötelező: ha a levelezőkiszolgáló nem ismeri, a levél nem megy ki.
- SMTP-n a STARTTLS kötelező: ha a levelezőkiszolgáló nem ismeri, a levél nem megy ki. (döntés a tervben)
- A kéréskorlát forráscímenként számol: ha minden kérés egy címről jön (rootless Docker, terheléselosztó TRUSTED_PROXIES nélkül), adja meg a valódi kliens-címet (TRUSTED_PROXIES) vagy a kivételt (HDID_RATE_LIMIT_EXEMPT_NETWORKS).
- TLS nélkül (terheléselosztó mögött) az ismeretlen kiszolgálónevű kérés elutasítva; a terheléselosztó felügyeletének címe az OPENHDID_MONITORING_ALLOW sorba kell.
- Előtte: A fő Valkey új plafonja 256 MB (noeviction): ha most ennél többet használ, a sorfeladatok megállnak; emelje az OPENHDID_VALKEY_MAXMEMORY értékét.
- Előtte: Külső Valkey mellett a munkamenetekhez egy második, allkeys-lru politikájú példány kell (REDIS_SESSION_*), a fő példányon noeviction.
- Előtte: Az adatbázisban demóadat van: élesben a migráció 64-es kóddal megáll; üres adatbázissal kell újrakezdeni (TROUBLESHOOTING.md, BIZ-03).
- Utána: Nézze át a szerepköröket az auditnaplóban (role.updated, role.created), és szükség esetén futtasd a hdid:make-admin parancsot.
- A gépen kívül: A terheléselosztó felügyeleti címét vegye fel az OPENHDID_MONITORING_ALLOW sorba, különben a /health 403-at ad neki.
- Új kulcs: `OPENHDID_NGINX_RATE_LIMIT`, `OPENHDID_NGINX_RATE_BURST`, `OPENHDID_NGINX_CONN_LIMIT`, `OPENHDID_NGINX_CLIENT_TIMEOUT`, `HDID_RATE_LIMIT_EXEMPT_NETWORKS`, `REDIS_SESSION_HOST`, `REDIS_SESSION_PORT`, `REDIS_SESSION_PASSWORD`, `REDIS_SESSION_USERNAME`, `REDIS_SESSION_DB`, `HDID_PRIORITY_QUEUE`, `MAIL_REQUIRE_TLS`
- Migráció: 2

#### 1.13.1 (2026-10-24)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.13.0 (2026-10-24) – címke kiadás nélkül, célnak nem választható

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.12.0 (2026-10-23)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Új kulcs: `CLIENT_ENTRA_TENANTS`
- Migráció: 0

#### 1.11.1 (2026-10-23)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.11.0 (2026-10-23) – címke kiadás nélkül, célnak nem választható

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Utána: Ellenőrizze a saját Ozeki-átjárón a kézbesítési lekérdezés műveletét és állapotszavait (OZEKI_STATUS_ACTION, OZEKI_DELIVERED_STATUSES).
- Új kulcs: `SMS_DELIVERY_CHECKS`, `OZEKI_STATUS_ACTION`, `OZEKI_DELIVERED_STATUSES`, `OZEKI_UNDELIVERED_STATUSES`
- Migráció: 1

#### 1.10.0 (2026-10-23)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Az első céges belépés a fiókot a szolgáltató azonosítójához köti; utána a fiók csak ezzel az azonosítóval lép be.
- Új kulcs: `USER_SSO_MATCH`, `USER_SSO_EMPLOYEE_ID_CLAIM`, `CLIENT_SSO_MATCH`, `CLIENT_SSO_EMPLOYEE_ID_CLAIM`, `HDID_SSO_REQUIRE_SUBJECT`
- Migráció: 1

#### 1.9.0 (2026-10-22)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: nem, egy karbantartási ablakban
- Egy sorba tett osztály változik: a sor a régi image-dzsel kiürül
- Migráció: 0

#### 1.8.1 (2026-10-22)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.8.0 (2026-10-21)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.7.1 (2026-10-21)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.7.0 (2026-10-21) – hibás kiadás, helyette: 1.7.1

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: igen
- `OPENHDID_FPM_PM`: a régi gyári érték (dynamic) cseréje, csak pontos egyezésnél
- `OPENHDID_FPM_MAX_CHILDREN`: a régi gyári érték (8) cseréje, csak pontos egyezésnél
- `OPENHDID_FPM_START_SERVERS`: a régi gyári érték (2) cseréje, csak pontos egyezésnél
- `OPENHDID_FPM_MIN_SPARE_SERVERS`: a régi gyári érték (2) cseréje, csak pontos egyezésnél
- `OPENHDID_FPM_MAX_SPARE_SERVERS`: a régi gyári érték (4) cseréje, csak pontos egyezésnél
- `OPENHDID_DB_BUFFER_POOL`: a régi gyári érték (512M) cseréje, csak pontos egyezésnél
- `OPENHDID_DB_MAX_CONNECTIONS`: a régi gyári érték (200) cseréje, csak pontos egyezésnél
- A(z) mariadb image-e változik: a konténer újra létrejön
- Előtte: Az első éjjeli karbantartás a 150 napnál régebbi auditbejegyzéseket archívumba viszi; ha az adatbázisban kell maradniuk, a frissítés előtt emelje a panel „Auditnapló az adatbázisban (nap)” beállítását.
- Éles telepítés használati profil nélkül: a profil adja a memóriaplafonokat és a folyamatszámokat (COMPOSE_FILE); a régi aktív méretkulcsok sorsa a terv env-részében látszik. (döntés a tervben)
- Új kulcs: `COMPOSE_FILE`
- Migráció: 2

#### 1.6.0 (2026-10-21)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Előtte: Listát váró ügyféltörzsnél az export kéréstörzsében a "{{ ids }}" helyett [{{ ids }}] kell (a panelen, az ügyféltörzs beállításainál).
- Utána: A munkatársi kétlépcsős belépés bekapcsolása előtt legalább két módot engedélyezz (alapból ki van kapcsolva).
- Új kulcs: `CLIENT_LOGIN_REQUIRE_EMD`, `HDID_MFA_PROVIDER_AMR`
- Migráció: 2

#### 1.5.2 (2026-10-15)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.5.1 (2026-10-14)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Az ADFS-belépés az e-mail-címet elsőként az emailaddress igényből veszi, és az access tokent is nézi.
- Az ADFS-belépés az e-mail-címet elsőként az emailaddress igényből veszi, és az access tokent is nézi. (döntés a tervben)
- Új kulcs: `USER_ADFS_EMAIL_CLAIM`, `USER_ADFS_SCOPES`, `USER_ADFS_RESOURCE`, `CLIENT_ADFS_EMAIL_CLAIM`, `CLIENT_ADFS_SCOPES`, `CLIENT_ADFS_RESOURCE`, `HDID_ADFS_DEBUG`
- Migráció: 0

#### 1.5.0 (2026-10-10)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.4.5 (2026-10-10)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.4.4 (2026-10-10)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Előtte: A konténerek a környezetből kapnak proxyt (HTTP_PROXY): a worker és az ütemező ezt eddig követte, mostantól egyik konténer sem; a kimenő proxyt a HDID_HTTP_PROXY sorba kell írni.
- Új kulcs: `HDID_HTTP_PROXY`, `HDID_NO_PROXY`
- Migráció: 0

#### 1.4.3 (2026-10-10)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Az induláskori ellenőrzés szigorúbb: ismeretlen APP_ENV, élesben üres adatbázis-jelszó és a mindenkit megbízhatónak vevő TRUSTED_PROXIES hiba; a frissítés ezt a csere előtt az új image-dzsel ellenőrzi.
- Előtte: Élesben üres a DB_PASSWORD: az adatbázis-fióknak jelszót kell adni (ALTER USER a migrációs fiókkal), és a .env-be írni; utána indítsa újra a frissítést.
- Előtte: A külső Valkey jelszó nélkül fut: állítson be jelszót a Valkey-n, és írja a REDIS_PASSWORD sorba; utána indítsa újra a frissítést.
- A gépen kívül: A mobil háttérrendszer kulcsához aláíró titok kell (különben 401 signature_required): egyeztessen a mobil üzemeltetőjével, a titkot a panelen adja meg.
- Migráció: 0

#### 1.4.2 (2026-10-09)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.4.1 (2026-10-09)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.4.0 (2026-10-09)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Új kulcs: `SHOW_SC`
- Migráció: 0

#### 1.3.2 (2026-10-08)

- Leállás: minden szolgáltatás újra létrejön; a két alkalmazásgép gördülően frissíthető: igen
- Minden szolgáltatás újra létrejön
- A naplózó-meghajtó local helyett json-file: minden konténer újra létrejön, és a korábbi naplók a docker compose logs kimenetéből eltűnnek.
- Migráció: 0

#### 1.3.1 (2026-10-08)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.3.0 (2026-10-07)

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: igen
- Előtte: Az adatbázis-jelszó titokfájlból jön (…_FILE a db.env-ben): a fájlt a mariadb és a migrate szolgáltatásba is csatolni kell a compose.override.yaml-ban.
- Migráció: 1

#### 1.2.1 (2026-10-06)

- Leállás: az adatbázis vagy a Valkey újraindul (rövid kiesés); a két alkalmazásgép gördülően frissíthető: igen
- A(z) mariadb image-e változik: a konténer újra létrejön
- Migráció: 0

#### 1.2.0 (2026-10-06)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: nem, egy karbantartási ablakban
- Kiléptetés: A céges belépés eddig kéretlenül kiadott, 400 napos „emlékezz rám” sütije érvényét veszti: az érintettek egyszer újra belépnek.
- Egy sorba tett osztály változik: a sor a régi image-dzsel kiürül
- A PHP futási korlátja 120 helyett 300 másodperc (a hosszú fájlimport miatt).
- A belépési hivatkozás 3 nap helyett 12 óráig érvényes; a migráció a régi alapértéket és a tárolt levélsablont is átírja.
- Új kulcs: `EMD_SYNC_ID_LIST_URL`
- Megszűnt kulcs: `USER_ENTRA_MOBILE_CLIENT_ID`
- Migráció: 5

#### 1.1.1 (2026-09-28)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0

#### 1.1.0 (2026-09-27)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: nem, egy karbantartási ablakban
- Migráció: 1

#### 1.0.1 (2026-09-24)

- Leállás: az alkalmazás újraindul (néhány másodperc); a két alkalmazásgép gördülően frissíthető: igen
- Migráció: 0
<!-- /install.sh upgrade doc -->

## English

### Guided upgrade: ./install.sh upgrade (from 1.17.0 on)

From 1.17.0 on one command upgrades, from any released version to any later one, with every item of
the releases in between (the per-release list below comes from the release's signed upgrade manifest,
`upgrade.manifest`). The plan comes first; nothing changes without its approval:

```sh
cd /opt/openhdid
./install.sh upgrade --plan-only    # the plan: keys, files, migrations, downtime, sign-out, manual steps
./install.sh upgrade                # the same plan, carried out after the approval
```

The run, in order: the release files checked with the keyless signature (Sigstore); the candidate `.env`
and files in a folder of their own, the own values untouched (an old default is replaced only on a
byte-exact match); the new image's start check and a real database and Valkey connection with the
candidate; the plan and the approval; quiescing (maintenance mode where needed, a running directory sync
awaited); a checked backup (`backup/<stamp>_frissites-<source>-<target>`, kept by the nightly rotation);
an atomic file swap; the migration; start; check. What can only be done afterwards also goes to
`.install/upgrade/<run>/teendok.txt`.

Unattended (in a change window, for example): first `--plan-only`, then
`./install.sh upgrade --answers answers.txt --yes --plan-hash <the plan hash>`. Decisions and
acknowledgements go to the answers file (`UPGRADE_<ID>=<choice>`, `UPGRADE_ACK_<ID>=yes`, mode 600); the
plan names the missing ones. With another plan the run stops with exit 3, changing nothing.

An interrupted or unwanted upgrade: `./install.sh upgrade --status` says where it is, `--resume` goes on,
`--rollback` steps back. After the migration the rollback restores from the backup: data written since
the backup is lost, and everybody signs out once. The database and Valkey images never go back to older
ones (an older Valkey cannot read the newer data file).

Network: the release files come from `github.com` and `objects.githubusercontent.com` (over the shell's
`https_proxy`), the images from `ghcr.io` (over the Docker daemon's proxy), the signature check goes to
`tuf-repo-cdn.sigstore.dev`, `rekor.sigstore.dev` and `fulcio.sigstore.dev` (over the shell's
`HTTPS_PROXY`). Exit codes: 0 done, 1 refused (nothing changed), 2 stopped after a change (`--status`),
3 another plan, 5 a manual step is needed first.

The guided upgrade of two application hosts (10k), the infra host and Kubernetes comes with 1.18.0;
until then the command writes the steps for the host (`.install/upgrade/utmutato-<source>-<target>.txt`),
and the manual steps below apply.

#### One-time bootstrap from 1.16.x or older

The old installer does not know `upgrade` yet: download the target's installer to an empty temporary
folder, check its signature and hash, and run it from there on the installation folder:

```sh
v=1.17.3
w=$(mktemp -d) && cd "$w"
base=https://github.com/adamfhun/openhdid/releases/download/v$v
curl -fsSL -O "$base/install.sh" -O "$base/SHA256SUMS" -O "$base/SHA256SUMS.sigstore.json"
chmod 755 "$w" && chmod 644 ./*
docker run --rm --read-only --tmpfs /tmp -e HOME=/tmp -e HTTPS_PROXY -e NO_PROXY -v "$w:/w:ro" \
  ghcr.io/sigstore/cosign/cosign:v3.1.6@sha256:7d08ec40d6f6fd9ced81a498c367ee6d4dd90d73218f58a791f78661bdbef769 \
  verify-blob --bundle /w/SHA256SUMS.sigstore.json \
  --certificate-identity "https://github.com/adamfhun/openhdid/.github/workflows/release.yml@refs/tags/v$v" \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com /w/SHA256SUMS
grep ' install.sh$' SHA256SUMS | sha256sum -c -        # macOS: shasum -a 256 -c
bash install.sh upgrade --install-dir /opt/openhdid --version $v
```

`install.sh` reaches the installation folder with the file swap; the old one stays in
`.install/upgrade/<run>/before/`. From then on the next upgrade is `./install.sh upgrade`.

### Manual upgrade (fallback)

The steps below are the way without the guided upgrade: on every installation up to 1.16.x, and until
1.18.0 on two application hosts (10k), the infra host and Kubernetes.

### 1. Preparation

```sh
v=1.17.3
cd /opt/openhdid
base=https://github.com/adamfhun/openhdid/releases/download/v$v
```

Read the release notes: `https://github.com/adamfhun/openhdid/releases/tag/v$v`.

### 2. Backup

```sh
./backup.sh
./backup.sh list
```

Without `backup.sh` (installations older than 1.4.1), download it first, from the same release:

```sh
curl -fsSL -O "$base/backup.sh" && chmod 755 backup.sh
```

### 3. The release files, verified

`.env`, `db.env` and `compose.override.yaml` are your own settings and are not replaced. The usage profile
file is part of the release: the `COMPOSE_FILE` line of `.env` points to it; with the 5k profile the
`profile-5k.yaml` asset goes to `profiles/5k/compose.yaml` (with the 10k profile `profile-10k.yaml` goes to
`profiles/10k/compose.yaml`, on both hosts; 10k on one host takes `profile-10k-single.yaml` to
`profiles/10k/single.yaml`; the infra host `profile-10k-infra.yaml` to `profiles/10k/infra.yaml`). `install.sh`
(the installer, checker and fixer) is part of the release too, an asset since 1.15.0.

```sh
curl -fsSL -O "$base/compose.yaml" -O "$base/backup.sh" -O "$base/install.sh" -O "$base/SHA256SUMS" -O "$base/profile-5k.yaml"
curl -fsSL -o env.example "$base/env.example"
sha256sum -c --ignore-missing SHA256SUMS
chmod 755 backup.sh install.sh
mkdir -p profiles/5k && mv profile-5k.yaml profiles/5k/compose.yaml
```

Every file reports `OK`. Without the profile file every `docker compose` command stops with
`compose file "profiles/5k/compose.yaml" set by COMPOSE_FILE environment variable is invalid`
(TROUBLESHOOTING.md, chapter 15); `./install.sh fix --only FILES-04` downloads a missing profile file too, with
its checksum.

### 4. New deployment keys

The keys of the new `env.example` that `.env` does not have yet. No output: no new key. New keys come
with defaults; add them only when the release notes or your needs call for it.

```sh
comm -13 <(grep -oE '^[A-Z0-9_]+' .env | sort -u) <(grep -oE '^[A-Z0-9_]+' env.example | sort -u)
```

The installer says the same: finding `ENV-01` of `./install.sh check` lists the missing keys, `ENV-02` the
removed ones, and `./install.sh fix --only ENV-01,ENV-02` appends the missing ones to `.env` with their comments
and defaults and comments the removed ones out (it deletes nothing), saving `.env` as `.env.bak-<stamp>` first.

On installations older than 1.7.0 `COMPOSE_FILE` shows up as new: adding it
(`COMPOSE_FILE=compose.yaml:profiles/5k/compose.yaml`) switches the usage profile on and needs the profile
file of step 3. Without the key the installation keeps running on the defaults of `compose.yaml` (one worker,
the image's PHP-FPM defaults), and the Capacity card of the system status shows no profile.

When upgrading from 1.13.1 or older, the new `compose.yaml` of step 3 is mandatory: `worker` also listens to the
priority queue (`HDID_PRIORITY_QUEUE=priority`), there is a new `valkey-sessions` service (a Valkey of the
sessions' own), and every service gets a memory ceiling. With the old `compose.yaml` (`command: [worker, default]`)
and the `HDID_PRIORITY_QUEUE=priority` line, sign-in codes are not sent: keep the key empty in that case. With the
bundled Valkey (`REDIS_HOST=valkey`) the session Valkey starts by itself with `docker compose up -d`; with an
external Valkey set up a second instance with `maxmemory-policy allkeys-lru` first and put its address into
`REDIS_SESSION_HOST`, `REDIS_SESSION_PORT`, `REDIS_SESSION_PASSWORD` and `REDIS_SESSION_DB` (until then the
sessions stay on the main Valkey and the Session store tile is yellow); `noeviction` is mandatory on the main one.
Moving the sessions signs everybody out once. Check the main Valkey's memory too: the bundled one starts with a
256mb limit; if it uses more now, raise `OPENHDID_VALKEY_MAXMEMORY` and `OPENHDID_VALKEY_MEM_LIMIT` first:

```sh
REDISCLI_AUTH="$(docker compose exec -T web php -r 'echo getenv("REDIS_PASSWORD");')" docker compose exec -T -e REDISCLI_AUTH valkey valkey-cli INFO memory | grep -E 'used_memory_human|maxmemory_human'
```

The password comes from the `web` container and reaches `valkey-cli` through an environment variable (the host
shell has no `REDIS_PASSWORD`, and it never lands on a command line); for a Valkey without a password leave out
the `REDISCLI_AUTH=…` prefix.

#### An old installation with the database defaults

An installation made from an older `env.example` keeps sessions, cache and queue in the database while the
bundled Valkey runs, often without a password. To recognise it:

```sh
grep -E '^(SESSION_DRIVER|CACHE_STORE|QUEUE_CONNECTION)=' .env
```

If one of them is `database`, moving over after the upgrade is recommended: `./install.sh fix --only ENV-07`. The
fix says what it does step by step and asks first: it saves `.env`, runs `docker compose stop web scheduler` (no
new job into the old queue), waits until the old queue is empty
(`docker compose exec worker php artisan queue:monitor database:priority,database:default,database:sync`, until
all three are 0), only then sets `REDIS_PASSWORD` (when empty), the `redis` compose profile and the three keys
to `redis`, and finally runs `docker compose up -d`. Everyone is signed out once and the cache is empty once; the
`failed_jobs` table and the Queues page of the panel stay, no data is deleted. When cancelled, `.env` stays
unchanged and web and the scheduler start again. The same by hand: TROUBLESHOOTING.md, chapter 21.

The other steps of this release (STARTTLS, request limit, reviewing the roles, Kubernetes NetworkPolicy, demo
data in production) are in the "Before upgrading" part of the CHANGELOG.

The upgrade from 1.15.0 or earlier to 1.15.1 or later signs everybody out once (remember-me cookies issued earlier do not sign them in again), the
rate counters start from zero, and step 5 recreates the bundled `mariadb` container too (`--local-infile=0`, a few seconds
without the database). From then on every change of `APP_URL` or `APP_KEY` signs everybody out the same way. In
production, with EWS mail, the new image does not start with `EWS_VERIFY_TLS=false`: after step 3,
`./install.sh check` reports it beforehand as finding `ENV-06` (TROUBLESHOOTING.md, chapter 10).

### 5. Upgrade

```sh
sed -i "s/^OPENHDID_VERSION=.*/OPENHDID_VERSION=$v/" .env
docker compose pull
docker compose up -d
docker compose ps
```

`migrate` runs and exits, then the other services restart on the new image; with one web instance
this is a few seconds of downtime.

### 6. Check

```sh
./install.sh check
docker compose exec web php artisan hdid:health
```

The exit code of `install.sh check` is 0 (fine), 1 (warnings) or 2 (errors); each finding comes with its cause,
the exact remedy and its TROUBLESHOOTING.md chapter. `./install.sh fix` repairs the fixable findings in guided
steps, each confirmed (saving `.env`, keeping its comments): the keys missing or removed after the upgrade, the
old database defaults, a stuck scheduler lock (`SCHED-01`), a missing profile file. The system status page shows
the new version in its header.

### Going back

Without migrations (see the release notes), setting the old version back is enough:

```sh
sed -i "s/^OPENHDID_VERSION=.*/OPENHDID_VERSION=<old version>/" .env
docker compose up -d
```

With migrations, restore the backup taken before the upgrade; it brings back and starts the old version too:

```sh
./backup.sh list
./backup.sh restore <name of the backup taken before the upgrade>
```

The sign-out is then done by the command of the restored old version: 1.15.0 and earlier releases still empty
the session and cache databases of Valkey with `FLUSHDB`, waiting queue jobs with them (the scheduler requeues
unsent messages within five minutes). From 1.15.1 the command deletes only the keys under the installation's key
prefix, and the queue stays.

### Two application hosts (10k profile)

Both hosts (A: primary, `COMPOSE_PROFILES=primary`, scheduler and master-data worker; B: secondary) use the same
external MariaDB, the two external Valkeys and the `storage` volume shared on NFS. First step 1 on both hosts, then
in this order.

**From 1.15.0 or earlier to 1.15.1 or later both hosts are upgraded in one maintenance window** (not rolling): the names of the locks and rate
counters carry the installation id and the sessions are bound to the installation, so the old and the new release
cannot run side by side. Before step 3 run `docker compose stop web worker` on both hosts (on host A the
`sync-worker` and the `scheduler` too), and neither host takes traffic until both are upgraded. The upgrade signs
everybody out once, and remember-me cookies issued earlier do not sign them in again; the `APP_URL` of both hosts
must match exactly.

0. **Infra host (only if you use the infra host of the two-host profile, and the release changed
   `profile-10k-infra.yaml` or the digest of the MariaDB and Valkey images; the "Before upgrading" part of the
   release notes says so).** The backup is made inside the MariaDB container, then the file is replaced, the
   changed services are recreated (a `configs.content` change takes effect only this way) and checked. Both
   application hosts lose the database and Valkey for a short while, so hosts B and A follow right away.

   ```sh
   docker compose exec -T mariadb sh -c 'MYSQL_PWD="$DB_PASSWORD" exec mariadb-dump -u"$DB_USERNAME" --single-transaction --no-tablespaces --default-character-set=utf8mb4 "$MARIADB_DATABASE"' | gzip > openhdid-infra-$(date +%F).sql.gz
   curl -fsSL -O "$base/profile-10k-infra.yaml" -O "$base/install.sh" -O "$base/SHA256SUMS"
   sha256sum -c --ignore-missing SHA256SUMS
   chmod 755 install.sh
   mv profile-10k-infra.yaml profiles/10k/infra.yaml
   docker compose pull
   docker compose up -d --wait --force-recreate mariadb valkey valkey-sessions
   ./install.sh check
   ```

1. **Back up before replacing the files and before the migration.** `backup.sh` does not back up an external database (the `database=external`
   line of `info.txt` says so): back MariaDB up with the server's own tool, the `storage` volume on the NFS
   server, `.env`, `db.env` and the `tls` folder on both hosts (`./backup.sh` runs on both and saves those; it
   saves `storage` twice, which does no harm).

   ```sh
   mariadb-dump --single-transaction -h <database host> -u <migration account> -p <database name> | gzip > openhdid-$(date +%F).sql.gz
   ./backup.sh
   ```
2. **The new files and keys on both hosts:** step 3 (the profile file is `profile-10k.yaml` here) and step 4. The
   `REDIS_SESSION_*` lines (the session Valkey) are the same in both hosts' `.env` and go in before host B is
   upgraded; the upgrade signs everyone out once. On an external Valkey the Valkey / Redis card is yellow while
   `REDIS_PREFIX` is the default: do not change the prefix during a rolling upgrade, but on both hosts at once,
   with `web` and `worker` stopped and the queue empty, because with different prefixes the two hosts' queues,
   locks and sessions drift apart.

   ```sh
   curl -fsSL -O "$base/compose.yaml" -O "$base/backup.sh" -O "$base/install.sh" -O "$base/SHA256SUMS" -O "$base/profile-10k.yaml"
   curl -fsSL -o env.example "$base/env.example"
   sha256sum -c --ignore-missing SHA256SUMS
   chmod 755 backup.sh install.sh
   mkdir -p profiles/10k && mv profile-10k.yaml profiles/10k/compose.yaml
   ```

3. **Host B:** step 5 (`OPENHDID_VERSION`, `docker compose pull`, `docker compose up -d`). `migrate` runs here: the
   new migrations run once under the shared Valkey lock, then `web` and `worker` start on the new image. Check host
   B: `docker compose ps` and step 6; the load balancer's liveness probe (`/up`) is green.
4. **Host A:** the same. `migrate` finds nothing left to do; `web`, `worker`, `sync-worker` and the scheduler start
   on the new image.
5. **Check both hosts:** `./install.sh check` (no scheduler and no master data worker may run on host B: `SVC-05`), `docker compose ps`, `hdid:health`; the system status header shows the new version.

**Both versions at once.** Between steps 3 and 4 the old version on host A runs on the new schema. This is allowed
unless the "Before upgrading" part of the release notes says otherwise (migrations add: new tables, columns,
indexes). If the notes ask for a simultaneous switch, run `docker compose stop web worker` on both hosts first,
upgrade host B, then host A, and only then let either take traffic.

**Going back.** Without migrations: set the old `OPENHDID_VERSION` back, `docker compose up -d`, on host A first,
then on B. With migrations: `docker compose stop` on both hosts; restore the database from the backup taken before
the upgrade with the server's tool; set the old `OPENHDID_VERSION` back on both hosts; on host A
`./backup.sh signout` (signs everybody out so that sign-ins revoked since the backup do not come back; the old
release's command still empties the session and cache databases of the shared Valkey with `FLUSHDB`, waiting queue
jobs with them), finally `docker compose up -d` on host A, then on B. Data written since the backup is lost.

### Kubernetes (20k profile)

The manifests are not release assets: they come from the release tag, where the `newTag` line of
`base/kustomization.yaml` already carries the release version. Back up first: a snapshot of the database with the
managed service's tool (going back relies on it). The new version's `.env` keys go into the `openhdid-env` Secret
(as listed by step 4), then:

```sh
git clone --depth 1 --branch "v$v" https://github.com/adamfhun/openhdid.git "openhdid-$v"
cd "openhdid-$v"
kubectl -n openhdid create secret generic openhdid-env --from-env-file=/opt/openhdid/.env --dry-run=client -o yaml | kubectl apply -f -
kubectl -n openhdid delete job openhdid-migrate --ignore-not-found
kubectl kustomize kubernetes/overlays/20k | kubectl apply -l app.kubernetes.io/component=migrate -f -
kubectl -n openhdid wait --for=condition=complete job/openhdid-migrate --timeout=600s
kubectl apply -k kubernetes/overlays/20k
kubectl -n openhdid rollout status deploy/openhdid-web --timeout=600s
```

The migration Job runs first (with the migration account, under the shared Valkey lock); only then does the full
`apply` replace the pods: the web with a rolling update (`maxUnavailable: 0`), the scheduler and the master-data
worker with the `Recreate` strategy. For the 10k overlay use `kubernetes/overlays/10k`. Check: `kubectl -n openhdid
get pods`, `kubectl -n openhdid exec deploy/openhdid-web -- php artisan hdid:health`; the system status header
shows the new version.

From 1.15.0 or earlier to 1.15.1 or later the old and the new pods run side by side during the minutes of the rolling update: the locks of the two
versions do not exclude each other, and a session created on an old pod then is signed out once more by a new pod.
Upgrade outside office hours; to avoid it entirely, stop the pods before the migration Job
(`kubectl -n openhdid scale deploy --all --replicas=0`), with an outage until the full `apply` is done.

**Going back.** Without migrations: `kubectl -n openhdid rollout undo deploy/openhdid-web deploy/openhdid-worker
deploy/openhdid-sync-worker deploy/openhdid-scheduler`. With migrations `rollout undo` is not enough (the old
version would run on the new schema): stop the pods (`kubectl -n openhdid scale deploy --all --replicas=0`),
restore the database from the backup taken before the upgrade with the managed service's tool, sign everybody out
before any pod starts, with the application's own command in a one-off pod (the image of the old release; the same
command `backup.sh` runs: it moves every account's session epoch on, deletes the tokens and uses up the live codes;
the old release's command still empties the session and cache databases of both Valkeys with `FLUSHDB`, waiting
queue jobs with them, while from 1.15.1 it deletes only the keys under the installation's key prefix; it reports
what it did):

```sh
kubectl -n openhdid run openhdid-signout --rm -i --restart=Never \
  --image=ghcr.io/adamfhun/openhdid:<old version> \
  --overrides='{"apiVersion":"v1","spec":{"automountServiceAccountToken":false,
    "securityContext":{"runAsNonRoot":true,"runAsUser":82,"runAsGroup":82,"seccompProfile":{"type":"RuntimeDefault"}},
    "containers":[{"name":"openhdid-signout","image":"ghcr.io/adamfhun/openhdid:<old version>",
      "args":["artisan","hdid:sign-out-all","--force","--reason=backup_restore"],
      "envFrom":[{"secretRef":{"name":"openhdid-env"}},{"secretRef":{"name":"openhdid-db-env"}}],
      "securityContext":{"allowPrivilegeEscalation":false,"capabilities":{"drop":["ALL"]}},
      "volumeMounts":[{"name":"tmp","mountPath":"/tmp"}]}],
    "volumes":[{"name":"tmp","emptyDir":{"medium":"Memory","sizeLimit":"64Mi"}}]}}'
```

Finally apply the old version's manifests from the old tag (the image of the finished migration Job cannot be
changed, so delete it first):

```sh
kubectl -n openhdid delete job openhdid-migrate --ignore-not-found
kubectl apply -k kubernetes/overlays/20k      # in a clone of the old tag
```

### If something gets stuck

- `pull` times out although `curl` reaches ghcr.io from the host: the Docker daemon needs its own proxy setting (operations manual, chapter 6).
- `permission denied … docker.sock`: the user is not in the `docker` group, or the membership needs a new login.
- A service keeps restarting: `docker compose logs --tail=50 <service>`; the `openhdid: ERROR:` line names the cause.
- `compose file "profiles/5k/compose.yaml" set by COMPOSE_FILE environment variable is invalid`: the `COMPOSE_FILE` line of `.env` names a profile file that has not been downloaded; step 3 downloads it (TROUBLESHOOTING.md, chapter 15). Running containers are not affected.
- `migrate` stops with exit code 64 and a "demo data" error: the production database holds demo data (TROUBLESHOOTING.md, chapter 16).
- Every page answers 400 "Unknown host name", or many 429/503 answers: TROUBLESHOOTING.md, chapters 17 and 18.
- Mail is not sent, the Mail tile is red with "TLS required": the SMTP server offers no STARTTLS (TROUBLESHOOTING.md, chapter 19).
- A scheduled task (the master data token refresh, for example) has not run since the upgrade: the lock of a scheduler stopped mid-run stayed; `./install.sh fix --only SCHED-01`, by hand `docker compose exec scheduler php artisan schedule:clear-cache` (TROUBLESHOOTING.md, chapter 22).
- Anything else: `./install.sh check`; for a bug report `./install.sh report` (a masked package on the host, uploaded nowhere).

### Upgrade items by release (from the upgrade manifest)

The guided upgrade carries out or asks for these items; in a manual upgrade the items of the skipped
releases apply as well. The list is generated (`./install.sh upgrade doc --lang en`); do not edit it by hand.

<!-- install.sh upgrade doc --lang en -->
#### 1.17.3 (2026-12-18)

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: yes
- The Exchange Windows authentication (EWS_AUTH=ntlm) runs on the application's own NTLMv2, and the image uses Alpine's libcurl; the setting stays the same.
- After: Send a test mail: docker compose exec web php artisan hdid:test-mail <address> --now; on "was refused" or "not kept open", chapter 13 of TROUBLESHOOTING.md says what to check.
- The mariadb image changes: the container is created again
- Migrations: 0

#### 1.17.2 (2026-12-11)

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: yes
- The valkey image changes: the container is created again
- The valkey-sessions image changes: the container is created again
- Migrations: 0

#### 1.17.1 (2026-12-08)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.17.0 (2026-12-07)

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: yes
- New image commands for the guided upgrade: check-connect (the database and Valkey with the candidate settings) and upgrade-eval (the candidate Compose configuration); during an upgrade the migrate role runs only for the upgrade itself.
- From 1.17.0 on ./install.sh upgrade leads the upgrade (plan, approval, checked backup, swap, migration, check, rollback); the env_file lines of compose.yaml come from variables, the worker, the sync-worker and the scheduler get a stop grace period.
- The mariadb image changes: the container is created again
- The valkey image changes: the container is created again
- The valkey-sessions image changes: the container is created again
- Migrations: 0

#### 1.16.3 (2026-12-02)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.16.2 (2026-11-30)

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: yes
- The mariadb image changes: the container is created again
- The valkey image changes: the container is created again
- The valkey-sessions image changes: the container is created again
- Migrations: 0

#### 1.16.1 (2026-11-23)

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: yes
- The mariadb image changes: the container is created again
- The valkey image changes: the container is created again
- The valkey-sessions image changes: the container is created again
- Valkey 9.2 writes its data file in a new format that older Valkey cannot read: a rollback does not restore the Valkey image.
- Migrations: 0

#### 1.16.0 (2026-11-19)

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: no, in one maintenance window
- The valkey image changes: the container is created again
- The valkey-sessions image changes: the container is created again
- After: Agents no longer see the PIN in the PIN dialog; if they tell it in person, turn on showing the PIN in the settings. With "Unique PINs" the shortest PIN is at least 6.
- New key: `HDID_ERROR_MAIL_TO`, `HDID_ERROR_MAIL_STATUSES`
- Migrations: 2

#### 1.15.5 (2026-11-18)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: no, in one maintenance window
- An empty SESSION_SECURE_COOKIE, SESSION_HTTP_ONLY, HDID_CSP_ENABLED, HDID_SSO_REQUIRE_SUBJECT or CLIENT_LOGIN_REQUIRE_EMD line now means the protection is on; only an explicit false turns it off.
- Before: With SESSION_HTTP_ONLY=false in production the container does not start: remove the line (or set it to true).
- Migrations: 4

#### 1.15.4 (2026-11-12)

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: yes
- The mariadb image changes: the container is created again
- Migrations: 0

#### 1.15.3 (2026-11-09)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.15.2 (2026-11-04)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.15.1 (2026-11-03) – a tag without a release, not a target

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: no, in one maintenance window
- Sign-out: Sessions, the second step and the "remember me" cookie are bound to the installation: everyone signs out once, and the rate counters start from zero.
- The mariadb image changes: the container is created again
- The valkey image changes: the container is created again
- The valkey-sessions image changes: the container is created again
- Sign-out and restore delete only the installation's prefixed keys from Valkey (SCAN, UNLINK or DEL), without FLUSHDB: queued jobs survive.
- Before: The external Valkey's application user needs SCAN and UNLINK (or DEL); FLUSHDB is no longer needed.
- Before: With EWS_VERIFY_TLS=false in production the container does not start: put the internal CA in the ca folder and remove the line (or set it to true).
- An empty EWS_VERIFY_TLS line now means the certificate check is on; only an explicit false turns it off.
- After: Review a customised sign-in mail template: the link stays in the body, it may not be in the subject.
- Migrations: 5

#### 1.15.0 (2026-10-26)

- Downtime: the scheduler stops during the upgrade; the two application hosts can upgrade one after the other: yes
- The scheduler's old locks are cleared while it is stopped
- Scheduled task locks follow the run time; the upgrade clears the old 24-hour lock while the scheduler is stopped.
- Sessions, cache and queue still use the database: switch now (downtime, one-time sign-out) or later with fix --only ENV-07.
- Sessions, cache and queue still use the database: switch now (downtime, one-time sign-out) or later with fix --only ENV-07. (a decision in the plan)
- After: The earlier valkey-cli examples were wrong (the password from the host shell, as an argument): use REDISCLI_AUTH from the web container (TROUBLESHOOTING.md).
- Migrations: 0

#### 1.14.1 (2026-10-26)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.14.0 (2026-10-26)

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: no, in one maintenance window
- Sign-out: Sessions move to the separate session Valkey: everyone signs out once.
- New service: valkey-sessions
- Every service is created again
- `OPENHDID_NGINX_WORKERS`: the old default (auto) replaced, on an exact match only
- nginx gets a request limit (20/s, burst 100, 16 concurrent connections) and a host-name filter (APP_URL, OPENHDID_EXTRA_HOSTS); every service has a memory limit.
- STARTTLS is required on SMTP: if the mail server does not offer it, mail does not go out.
- STARTTLS is required on SMTP: if the mail server does not offer it, mail does not go out. (a decision in the plan)
- The request limit counts per source address: if every request comes from one address (rootless Docker, a load balancer without TRUSTED_PROXIES), pass the real client address (TRUSTED_PROXIES) or exempt it (HDID_RATE_LIMIT_EXEMPT_NETWORKS).
- Without TLS (behind a load balancer) a request with an unknown host name is refused; the load balancer's monitoring address belongs in OPENHDID_MONITORING_ALLOW.
- Before: The main Valkey's new limit is 256 MB (noeviction): if it uses more now, queued jobs stop; raise OPENHDID_VALKEY_MAXMEMORY.
- Before: With an external Valkey, sessions need a second instance with the allkeys-lru policy (REDIS_SESSION_*), and noeviction on the main one.
- Before: The database holds demo data: in production the migration stops with code 64; start again with an empty database (TROUBLESHOOTING.md, BIZ-03).
- After: Review the roles in the audit log (role.updated, role.created), and run hdid:make-admin if needed.
- Outside the host: Add the load balancer's monitoring address to OPENHDID_MONITORING_ALLOW, otherwise /health answers it with 403.
- New key: `OPENHDID_NGINX_RATE_LIMIT`, `OPENHDID_NGINX_RATE_BURST`, `OPENHDID_NGINX_CONN_LIMIT`, `OPENHDID_NGINX_CLIENT_TIMEOUT`, `HDID_RATE_LIMIT_EXEMPT_NETWORKS`, `REDIS_SESSION_HOST`, `REDIS_SESSION_PORT`, `REDIS_SESSION_PASSWORD`, `REDIS_SESSION_USERNAME`, `REDIS_SESSION_DB`, `HDID_PRIORITY_QUEUE`, `MAIL_REQUIRE_TLS`
- Migrations: 2

#### 1.13.1 (2026-10-24)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.13.0 (2026-10-24) – a tag without a release, not a target

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.12.0 (2026-10-23)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- New key: `CLIENT_ENTRA_TENANTS`
- Migrations: 0

#### 1.11.1 (2026-10-23)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.11.0 (2026-10-23) – a tag without a release, not a target

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- After: Check the delivery-report action and status words on your own Ozeki gateway (OZEKI_STATUS_ACTION, OZEKI_DELIVERED_STATUSES).
- New key: `SMS_DELIVERY_CHECKS`, `OZEKI_STATUS_ACTION`, `OZEKI_DELIVERED_STATUSES`, `OZEKI_UNDELIVERED_STATUSES`
- Migrations: 1

#### 1.10.0 (2026-10-23)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- The first company sign-in binds the account to the provider's identifier; from then on the account signs in only with that identifier.
- New key: `USER_SSO_MATCH`, `USER_SSO_EMPLOYEE_ID_CLAIM`, `CLIENT_SSO_MATCH`, `CLIENT_SSO_EMPLOYEE_ID_CLAIM`, `HDID_SSO_REQUIRE_SUBJECT`
- Migrations: 1

#### 1.9.0 (2026-10-22)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: no, in one maintenance window
- A queued class changes: the queue is drained with the old image
- Migrations: 0

#### 1.8.1 (2026-10-22)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.8.0 (2026-10-21)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.7.1 (2026-10-21)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.7.0 (2026-10-21) – a faulty release, instead: 1.7.1

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: yes
- `OPENHDID_FPM_PM`: the old default (dynamic) replaced, on an exact match only
- `OPENHDID_FPM_MAX_CHILDREN`: the old default (8) replaced, on an exact match only
- `OPENHDID_FPM_START_SERVERS`: the old default (2) replaced, on an exact match only
- `OPENHDID_FPM_MIN_SPARE_SERVERS`: the old default (2) replaced, on an exact match only
- `OPENHDID_FPM_MAX_SPARE_SERVERS`: the old default (4) replaced, on an exact match only
- `OPENHDID_DB_BUFFER_POOL`: the old default (512M) replaced, on an exact match only
- `OPENHDID_DB_MAX_CONNECTIONS`: the old default (200) replaced, on an exact match only
- The mariadb image changes: the container is created again
- Before: The first nightly maintenance moves audit entries older than 150 days to the archive; if they must stay in the database, raise the panel's "Audit log in the database (days)" setting before the upgrade.
- A production installation without a sizing profile: the profile sets the memory limits and process counts (COMPOSE_FILE); what happens to the old active sizing keys is in the env part of the plan. (a decision in the plan)
- New key: `COMPOSE_FILE`
- Migrations: 2

#### 1.6.0 (2026-10-21)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Before: For a directory that expects a list, the export request body needs [{{ ids }}] instead of "{{ ids }}" (in the panel, in the directory settings).
- After: Before turning on staff two-step sign-in, allow at least two methods (it is off by default).
- New key: `CLIENT_LOGIN_REQUIRE_EMD`, `HDID_MFA_PROVIDER_AMR`
- Migrations: 2

#### 1.5.2 (2026-10-15)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.5.1 (2026-10-14)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- ADFS sign-in takes the e-mail address from the emailaddress claim first, and reads the access token too.
- ADFS sign-in takes the e-mail address from the emailaddress claim first, and reads the access token too. (a decision in the plan)
- New key: `USER_ADFS_EMAIL_CLAIM`, `USER_ADFS_SCOPES`, `USER_ADFS_RESOURCE`, `CLIENT_ADFS_EMAIL_CLAIM`, `CLIENT_ADFS_SCOPES`, `CLIENT_ADFS_RESOURCE`, `HDID_ADFS_DEBUG`
- Migrations: 0

#### 1.5.0 (2026-10-10)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.4.5 (2026-10-10)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.4.4 (2026-10-10)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Before: The containers get a proxy from the environment (HTTP_PROXY): the worker and the scheduler used to follow it, from now on no container does; write the outbound proxy to HDID_HTTP_PROXY.
- New key: `HDID_HTTP_PROXY`, `HDID_NO_PROXY`
- Migrations: 0

#### 1.4.3 (2026-10-10)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- The start-up check is stricter: an unknown APP_ENV, an empty database password in production and a TRUSTED_PROXIES that trusts everyone are errors; the upgrade checks this with the new image before the swap.
- Before: DB_PASSWORD is empty in production: give the database account a password (ALTER USER with the migration account) and write it to .env, then run the upgrade again.
- Before: The external Valkey runs without a password: set one on the Valkey and write it to REDIS_PASSWORD, then run the upgrade again.
- Outside the host: The mobile backend's key needs a signing secret (otherwise 401 signature_required): agree with the mobile operator and set the secret in the panel.
- Migrations: 0

#### 1.4.2 (2026-10-09)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.4.1 (2026-10-09)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.4.0 (2026-10-09)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- New key: `SHOW_SC`
- Migrations: 0

#### 1.3.2 (2026-10-08)

- Downtime: every service is created again; the two application hosts can upgrade one after the other: yes
- Every service is created again
- The logging driver is json-file instead of local: every container is recreated, and the earlier logs disappear from docker compose logs.
- Migrations: 0

#### 1.3.1 (2026-10-08)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.3.0 (2026-10-07)

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: yes
- Before: The database password comes from a secret file (…_FILE in db.env): mount the file into the mariadb and the migrate service as well, in compose.override.yaml.
- Migrations: 1

#### 1.2.1 (2026-10-06)

- Downtime: the database or Valkey restarts (a short outage); the two application hosts can upgrade one after the other: yes
- The mariadb image changes: the container is created again
- Migrations: 0

#### 1.2.0 (2026-10-06)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: no, in one maintenance window
- Sign-out: The 400-day "remember me" cookie that company sign-in issued unasked stops working: those users sign in once more.
- A queued class changes: the queue is drained with the old image
- The PHP execution limit is 300 seconds instead of 120 (for long file imports).
- The sign-in link is valid for 12 hours instead of 3 days; the migration also rewrites the old default and the stored mail template.
- New key: `EMD_SYNC_ID_LIST_URL`
- Removed key: `USER_ENTRA_MOBILE_CLIENT_ID`
- Migrations: 5

#### 1.1.1 (2026-09-28)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0

#### 1.1.0 (2026-09-27)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: no, in one maintenance window
- Migrations: 1

#### 1.0.1 (2026-09-24)

- Downtime: the application restarts (a few seconds); the two application hosts can upgrade one after the other: yes
- Migrations: 0
<!-- /install.sh upgrade doc -->
