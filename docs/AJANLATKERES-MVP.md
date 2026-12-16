# A Kompasz négylépéses ajánlatkérője

A `wordpress/kompasz-brief` külön WordPress-bővítmény. A `kompasz-core` szolgáltatásait, ügynökségeit és közvetlen e-mailre vonatkozó előfizetési szabályát használja. A főágon lévő 1.5.1-es adatmodellhez készült. A saját projektjeit külön tárolja. A hagyományos ajánlatkérés, a CF7 és az esetleg másik ágon fejlesztett projektfiók adatait nem migrálja.

## Telepítés

1. A Git-tár gyökeréből futtasd a `bash scripts/zip-brief-mvp.sh` parancsot. A létrejövő `dist/kompasz-brief.zip` csak a kiegészítőt tartalmazza. A meglévő teljesoldalas deploy külön kezeli a témát és az alapbővítményt.
2. Aktív Kompasz alapbővítmény mellett töltsd fel és kapcsold be a kiegészítőt WordPressben. Fejlesztői példányon ellenőrizd az adatmodell és a téma egyezését. A teszt idejére a WordPress kimenő leveleit irányítsd helyi levélfogóba.
3. A magyar útvonal `/ajanlatkeres/?ai=1`, a német `/angebotsanfrage/?ai=1`. A `szolgaltatas` és az `ugynokseg` paraméterek az adott oldal helyi azonosítóit fogadják. A kérdőjel utáni paraméterekkel együtt zárd ki az útvonalat az oldalgyorsítótárból, mert belépve személyes adatokat mutat. A bővítmény küld gyorsítótárazást tiltó fejléceket is.
4. A szerveren állítsd be a `KOMPASZ_OPENAI_KEY` WordPress-konstanst vagy az `OPENAI_API_KEY` környezeti változót. Az alapmodell `gpt-4.1-mini`, a `KOMPASZ_OPENAI_MODEL` konstanssal módosítható. A modellnek támogatnia kell a Responses API strukturált kimenetét és a webes keresést. Kulcs nélkül is kitölthető az űrlap.
5. A telepítés visszavonásához a kiegészítő kikapcsolható. Az addig mentett projektek és felhasználók megmaradnak.

## Felhasználói út

1. A látogató saját szöveget ír, mintát választ vagy helyben beolvas egy TXT/MD fájlt. A korlát 4000 karakter. A szolgáltatást kiválaszthatja, automatikus felismeréskor a második képernyőn javíthatja.
2. A webcím opcionális. A cégkeresés csak külön gombnyomásra indul. Csak az adott domain keresési forrásai között szereplő HTTPS-hivatkozás mellett fogadunk el javaslatot. A létszám és a többi cégadat ellenőrzendő. Az ügynökségi minimum külön mező.
3. A piac határozza meg a pénznemet, a kereteket és az adatbázist. A nyelv prioritása a kézi választás, a böngésző támogatott nyelve, majd az ország nyelve. Ha nincs kézi választás, az AI a beírt szöveg támogatott nyelvére válthat. A kezelőfelület magyar, német és angol, az egyedi taxonómianevek a helyi adatbázisból származnak. A piac a `kompasz_brief_market` szűrővel állítható.
4. A szerkeszthető kiírás mellé legfeljebb öt ügynökség kerül. A szolgáltatás, a megadott város és a létszám határozott szűrő. A sorrend az előválasztás, az iparági egyezés, az értékelés és a véleményszám alapján készül. A keret és a kezdés a kiírás része. Csak igazolható létszám kerülhet be, például a 11–50 sáv nem elég egy 20 fős minimumhoz. Beküldéskor a szerver ismét ellenőrzi a címzetteket.

A kapcsolattartó adatait ezután kérjük be. Új e-mail-címnél tíz percig használható ellenőrző kódot küldünk. Sikeres ellenőrzés és jóváhagyás után egy WordPress-felhasználó (subscriber) és egy privát `kbrief_project` bejegyzés jön létre. A belépett megrendelő a `#profile` nézetben állíthat be jelszót a WordPress jelszó-visszaállításával. Meglévő e-mail esetén a hozzá tartozó fiókba kell belépni. A visszatéréshez a böngésző az adott lapon a projektet legfeljebb 30 percig érvényes piszkozatként kezeli.

Az ügynökségi címzett közvetlen kézbesítési jog hiányában az adminisztrátoron keresztül kapja meg a feladatot. Ilyenkor az adminisztrátornak továbbítania kell az adott ügynökséghez tartozó levelet. Az egyedi érdeklődési hivatkozás 14 napig érvényes, a címzett személyes kapcsolati adatokat érhet el vele. Kizárólag a megfelelő címzettnek továbbítható. A link megnyitása önmagában nem tárja fel az adatokat. A Projektjeim nézet a legutóbbi 30 projektet mutatja. Az elküldött állapot a WordPress levélküldőjének visszajelzése.

Az AI engedélyezésekor a szolgáltatóhoz a projekt szövege és a választott szakmai feltételek, cégkereséskor a domain kerül. A profilmezőket külön kezeljük. A szabad szövegből a program megkísérli kiszűrni az e-mail-címeket és telefonszámokat. A szövegben kézzel megadott egyéb azonosítók a kiírásban maradhatnak. Élesítés előtt az adatkezelési tájékoztatót, a megőrzési időt és az adatfeldolgozói beállításokat a konkrét piachoz kell igazítani.

## Ellenőrzés

- `php scripts/wp/brief-mvp-test.php` ellenőrzi a létszámhatárokat és a kapcsolati adatok maszkolását.
- `node --check wordpress/kompasz-brief/assets/brief.js` ellenőrzi a böngészős kód szintaxisát.
- Helyi tesztben ellenőrizendő a HU/HUF és DE/EUR párosítás nyelvváltás után, a kulcs nélküli út, az AI-válasz módosítása, az eredeti címzett kiesése szűréskor, a hibás kód, a jogosulatlan címzett, a sikeres profilkészítés és külön munkamenetben az érdeklődési hivatkozás. Teszt közben a `pre_wp_mail` és `pre_http_request` szűrőkkel kiváltható a levélküldés és az OpenAI-hívás.
