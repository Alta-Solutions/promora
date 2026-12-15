# Plan implementacije grupa filtera promocija

**Status: implementirano.** Forme, pregled, sinhronizacija i arhiva koriste
grupisane filtere. Stari ravan JSON čita se kao jedna grupa `all`.
Vrijednosti unutar jednog višestrukog filtera, poput liste SKU-ova ili
kategorija, kombinuju se operatorom OR. Postupak provjere je u
[uputstvu za testiranje](testing.md).

## Cilj i pravila podudaranja

- Inkluzivna pravila organizovati u grupe. Svaka grupa bira `all` (svi uslovi,
  AND) ili `any` (bilo koji uslov, OR). Između grupa uvijek važi AND.
- Izuzeća ostaju izvan grupa: proizvod se izuzima ako odgovara bilo kojem
  postojećem pravilu izuzeća. Višestruke vrijednosti unutar jednog pravila
  zadržavaju sadašnju OR logiku.
- Ne uvoditi ugniježđene grupe ni operator između grupa. Na primjer,
  `(SKU odgovara OR kategorija odgovara) AND vidljivost odgovara` predstavlja
  jedna `any` grupa i jedna `all` grupa.
- Pravilo se procjenjuje nad istim redom roditeljskog proizvoda ili varijante
  kao danas. Grupe ne mijenjaju postojeći izbor promocije po prioritetu,
  provjeru cijene i Omnibus pravila.

## Format i kompatibilnost podataka

Kolona `promotions.filters` ostaje JSON; SQL migracija šeme nije potrebna.
Novi format koristi listu pravila da se isti tip filtera može ponoviti u
različitim grupama bez prepisivanja prethodne vrijednosti:

```json
{
  "include_groups": [
    {
      "operator": "any",
      "rules": [
        { "type": "sku:in", "value": ["SKU-1", "SKU-2"] },
        { "type": "categories:in", "value": [408] }
      ]
    },
    {
      "operator": "all",
      "rules": [
        { "type": "is_visible", "value": true }
      ]
    }
  ],
  "exclude": { "sku:in": ["SKIP-1"] },
  "_block_below_cost_price": true,
  "_manual_unblocked_items": ["v_123"]
}
```

`exclude`, `_block_below_cost_price` i `_manual_unblocked_items` ostaju na
vrhu objekta, sa postojećim značenjem. Prisustvo ključa `include_groups`
razlikuje novi format od starog. Novi zahtjev sa neispravnom strukturom,
nepoznatim operatorom ili nepodržanim tipom pravila mora vratiti grešku;
ne smije se tiho protumačiti kao promocija bez filtera. Prazna pravila i
grupe se ne upisuju. Nula inkluzivnih grupa zadržava sadašnje značenje
promocije bez inkluzivnih uslova (cijeli katalog), uz jasno upozorenje u
formi.

## Migracija postojećih promocija

1. Jedan zajednički parser prihvata stari i novi format. Svaki stari
   inkluzivni ključ pretvara *u memoriji* u pravilo jedne grupe `all`.
   Izuzeća i kontrolne vrijednosti prenosi odvojeno, bez promjene.
2. Čitanje promocije, preview i worker ne mijenjaju JSON u bazi. Prvo
   uspješno čuvanje iz forme upisuje novi format. Dupliranje koristi isti
   parser. Arhivirani JSON i istorijski zapisi se ne prepisuju.
3. Kanonsko poređenje izjednačava stari ravan zapis i odgovarajuću jednu
   `all` grupu, uključujući poredak pravila i višestrukih vrijednosti.
   Sama promjena formata ne zakazuje sinhronizaciju i ne mijenja
   `omnibus_terms_updated_at`; stvarna promjena obuhvata koristi postojeći
   postupak sinhronizacije.
4. Ako se u drugoj bazi pojavi stari ključ koji novi parser ne poznaje,
   sačuvati izvorni zapis i prikazati grešku pri pokušaju konverzije.
   Nepoznato pravilo se ne smije neprimjetno izgubiti pri čuvanju.

Read-only pregled lokalnog produkcionog dumpa našao je 433 promocije sa
validnim starim JSON formatom. Njih 119 ima više tipova inkluzivnih filtera;
jedna ima praznu vrijednost `sku:in`. To je presjek dumpa, a ne pretpostavka
o svim prodavnicama ili budućim podacima.

## Poslovi po dijelovima aplikacije

- **Forme i kontroler:** u kreiranju i izmjeni prikazati grupe, izbor
  `svi/bilo koji`, dodavanje i uklanjanje grupe i pravila. Novi nacrt počinje
  jednom `all` grupom. Zadržati postojeće birače kategorija, brendova,
  custom fields, SKU-ova i varijanti. Duplikat i forma nakon greške moraju
  sačuvati grupe i vrijednosti. Preview mora prikazati upozorenje za nula
  efektivnih inkluzivnih uslova.
- **Keš i SQL:** izdvojiti SQL predikat pojedinačnog pravila, sastaviti
  zagrađene `AND`/`OR` izraze grupa, pa ih povezati sa AND i postojećim
  izuzećima. Isti izraz koristiti pri izboru, brojanju, statistici,
  preview-u i sinhronizaciji. Zadržati parametrizaciju i `store_hash` u
  glavnom upitu i svim podupitima.
- **Provjera kandidata:** `PromotionService` mora primjenjivati iste grupe
  u PHP provjeri pri sync-u, webhooku, korekcijama i izboru najbolje
  promocije. Normalizacija za poređenje, preview kursor i kontrola Omnibus
  termina moraju razlikovati stvarnu promjenu uslova od promjene formata.
- **Arhiva i dodatni endpoint:** tekst arhive treba čitljivo pokazati
  operator unutar svake grupe i AND između grupa, uz čitanje starih arhiva.
  `ApiController::test_filters` treba preusmjeriti na lokalni keš i isto
  tumačenje grupa; `include_groups` se ne smije slati kao BigCommerce API
  filter.
- **Dokumentacija:** po završetku implementacije ažurirati
  [tokove rada](workflows.md), [opis baze](database.md) i uputstva za
  testiranje stvarnim ponašanjem, a ovaj dokument označiti kao realizovan
  ili ga zamijeniti referencom na implementaciju.

## Provjera i uvođenje

- Testirati `all`, `any`, više grupa, ponovljen tip pravila, višestruke
  vrijednosti, izuzeća, prazne vrijednosti i neispravan JSON. SQL izbor i
  PHP provjera moraju vratiti isti skup roditelja i varijanti, uključujući
  putanju sa i bez indeksa kategorija.
- Na izolovanoj test bazi uporediti rezultat starih filtera sa rezultatom
  njihove konverzije, naročito za promocije sa više tipova pravila i praznim
  `sku:in`. Provjeriti da čuvanje bez logičke promjene ne zakazuje sync.
- Provjeriti kreiranje, izmjenu, dupliranje, birač SKU-ova i varijanti,
  preview i njegove stranice, te vraćanje forme poslije greške. Pokrenuti
  fokusirane PHPUnit testove, `php -l` za izmijenjene PHP datoteke i
  `git diff --check`. Testovi ne smiju pisati na BigCommerce.
- Prvo uvesti čitanje oba formata na sve web procese i workere, zatim
  omogućiti upis novog formata. Tokom zamjene verzije pauzirati upise promocija
  i stare workere, pa ih ponovo pustiti kada nove verzije čitaju oba formata.
  Stari worker ne razumije `include_groups`
  i može preširoko obuhvatiti proizvode. Poslije prvog grupisanog upisa
  povratak na staru verziju zahtijeva vraćanje odgovarajućeg JSON zapisa
  ili ispravku unaprijed; ne pokretati stari worker nad takvom bazom.
