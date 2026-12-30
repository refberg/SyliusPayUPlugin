# Sylius PayU Plugin

[![Build](https://github.com/refberg/SyliusPayUPlugin/actions/workflows/build.yaml/badge.svg?branch=main)](https://github.com/refberg/SyliusPayUPlugin/actions/workflows/build.yaml)
[![Quality Gate](https://sonarcloud.io/api/project_badges/measure?project=refberg_SyliusPayUPlugin&metric=alert_status)](https://sonarcloud.io/summary/overall?id=refberg_SyliusPayUPlugin)
[![Latest version](https://img.shields.io/packagist/v/refberg/sylius-payu-plugin)](https://packagist.org/packages/refberg/sylius-payu-plugin)
[![Downloads](https://img.shields.io/packagist/dt/refberg/sylius-payu-plugin)](https://packagist.org/packages/refberg/sylius-payu-plugin)
[![PHP](https://img.shields.io/badge/PHP-8.2%20%7C%208.3%20%7C%208.4%20%7C%208.5-777bb4)](composer.json)
[![Sylius](https://img.shields.io/badge/Sylius-2.2%20%7C%202.3-1abb9c)](https://sylius.com)
[![Symfony](https://img.shields.io/badge/Symfony-6.4%20%7C%207.4%20%7C%208-000000)](https://symfony.com)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](phpstan.neon)
[![License](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

[English version](README.md)

Bramka płatności PayU dla Syliusa 2, oparta na systemie Payment Request Syliusa i PayU REST API v2.1.
Plugin nie używa Payum.

## Funkcje

- Płatność na stronie PayU (przekierowanie) w checkoucie sklepu i przez API Syliusa.
- Stan płatności zmienia tylko podpisane powiadomienie od PayU albo bezpośrednie zapytanie do API PayU.
  Powrót klienta z PayU nigdy nie jest traktowany jako potwierdzenie zapłaty.
- Powiadomienia są weryfikowane (`OpenPayu-Signature`). Następnie zamówienie jest ponownie pobierane z API PayU
  i porównywane z płatnością w Syliusie: identyfikator zamówienia PayU, `extOrderId`, POS ID, kwota i waluta.
- Duplikaty i powiadomienia w złej kolejności nie zmieniają wyniku i nigdy nie opłacają zamówienia dwa razy.
- Pełne zwroty z panelu admina; zwroty zlecone w panelu PayU są synchronizowane.
- Anulowanie płatności w Syliusie anuluje otwarte zamówienie w PayU.
- Dane dostępowe są przechowywane w postaci zaszyfrowanej przez Syliusa i nie trafiają do logów.

Poza zakresem: zapisane karty, płatności cykliczne, osadzony formularz karty, zwroty częściowe zlecane z Syliusa.

## Wymagania

| Sylius  | PHP     | Symfony                                 |
|---------|---------|-----------------------------------------|
| 2.2.12+ | 8.2–8.4 | 6.4, 7.4                                |
| 2.3.2+  | 8.3–8.5 | 6.4, 7.4, 8.x (8.x wymaga PHP 8.4+)     |

Plugin wymaga Syliusa 2.2.12+ lub 2.3.2+, bo wcześniejsze wydania mają błędy Syliusa w przepływie płatności: przed
2.2.12 i 2.3.2 ponowna płatność w sklepie tą samą metodą po dwóch nieudanych żądaniach płatności może skończyć się
błędem HTTP 500 (`NonUniqueResultException` w Syliusie); przed 2.2.10 Sylius nie deklaruje konfliktu
z `doctrine/orm` 3.7+, z którym anulowanie żądania płatności kończy się błędem; a przed 2.2.9 Shop API przyjmuje akcję
`refund` żądania płatności. Używaj najnowszego wydania 2.2.x lub 2.3.x: starsze wydania mają znane podatności
(Composer odmawia ich instalacji, jeśli nie wyłączysz blokady bezpieczeństwa).

Stan na 2026-12-30: Composer nie wykona też nowej instalacji na Symfony 6.4 bez wyłączenia blokady bezpieczeństwa, bo
wydania API Platform obsługujące Symfony 6.4 mają znane podatności. Używaj Symfony 7.4 lub nowszego.

API Platform 5.1 nie jest jeszcze obsługiwane: z Syliusem 2.3.5 alias API Platform
`ApiPlatform\Metadata\UriVariablesFromIriInterface` wskazuje klasę Syliusa, która nie implementuje tego interfejsu,
a z Syliusem 2.3.6 dzieje się to samo, gdy `api-platform/metadata` 5.1 jest zainstalowane z `api-platform/symfony` 5.0.
Dlatego plugin deklaruje `conflict` z `api-platform/metadata` 5.1+, którego wymaga każdy komponent API Platform 5.1.

Sklep Syliusa (`SyliusShopBundle`) i panel admina (`SyliusAdminBundle`) są opcjonalne, więc plugin działa także
w aplikacjach udostępniających tylko API.

Maszyna stanów `sylius_payment` musi używać adaptera Symfony Workflow, który jest domyślny w Syliusie.
Plugin wysyła zwroty i anulowania do PayU z listenerów zdarzeń `workflow.sylius_payment.completed.refund`
i `workflow.sylius_payment.completed.cancel`. Gdy `sylius_payment` używa adaptera winzou
(`winzou_state_machine` w `sylius_state_machine_abstraction.graphs_to_adapters_mapping` lub `default_adapter`),
zwroty i anulowania zrobione w Syliusie nie trafiają do PayU i trzeba je wykonać w panelu PayU.

## Instalacja

1. Zainstaluj pakiet:

   ```bash
   composer require refberg/sylius-payu-plugin
   ```

2. Zarejestruj bundle w `config/bundles.php`, jeśli Symfony Flex tego nie zrobił:

   ```php
   Refberg\SyliusPayUPlugin\RefbergSyliusPayUPlugin::class => ['all' => true],
   ```

3. Zaimportuj konfigurację w `config/packages/refberg_sylius_payu.yaml`:

   ```yaml
   imports:
       - { resource: "@RefbergSyliusPayUPlugin/config/config.yaml" }
   ```

4. Upewnij się, że istnieje klucz szyfrowania konfiguracji bramek (Sylius tworzy go podczas instalacji):

   ```bash
   bin/console sylius:payment:generate-key
   ```

5. Tylko w aplikacjach bez sklepu Syliusa: zaimportuj trasę powiadomień o płatności, którą Sylius importuje
   zwykle razem z trasami sklepu, w `config/routes/sylius_payment.yaml`:

   ```yaml
   sylius_payment_notify:
       resource: "@SyliusPaymentBundle/Resources/config/routing/integrations/sylius.yaml"
   ```

   Bez tej trasy żądania capture kończą się błędem, a PayU nie może dostarczyć powiadomień. W aplikacji z panelem admina
   nie da się też wyświetlić strony edycji metody płatności PayU, bo pokazuje ona adres powiadomień.
   Klienci API muszą też przesyłać `continue_url` w payloadzie capture (zobacz [API](#api)).

Migracje bazy danych nie są potrzebne. Plugin trzyma swoje dane w `sylius_payment.details`.

## Konfiguracja

W panelu admina przejdź do **Konfiguracja → Metody płatności → Utwórz → PayU** i uzupełnij:

| Pole                        | Nazwa w panelu PayU               |
|-----------------------------|-----------------------------------|
| Środowisko                  | sandbox lub produkcja             |
| Id punktu płatności         | `pos_id`                          |
| Drugi klucz (MD5)           | drugi klucz (MD5)                 |
| OAuth – `client_id`         | protokół OAuth – `client_id`      |
| OAuth – `client_secret`     | protokół OAuth – `client_secret`  |

Drugi klucz i `client_secret` nie są ponownie wyświetlane po zapisaniu.
Zostaw te pola puste, aby zachować zapisane wartości.

Adres powiadomień jest przekazywany do PayU przy każdym zamówieniu, więc nie trzeba go ustawiać w panelu PayU.
Ma postać `https://<twój-sklep>/payment-methods/<KOD_METODY_PŁATNOŚCI>`.

W panelu PayU zostaw włączony **automatyczny odbiór płatności (autoReceive)** dla punktu płatności.
Przy zamówieniach czekających na ręczne potwierdzenie (`WAITING_FOR_CONFIRMATION`) płatność w Syliusie ma stan `processing` (nieopłacona).

PayU ponawia powiadomienie, dopóki nie dostanie odpowiedzi HTTP 200, maksymalnie przez 72 godziny. Jeśli firewall
filtruje ruch przychodzący, dopuść serwery powiadomień PayU:

- produkcja: 185.68.12.10, 185.68.12.11, 185.68.12.12, 185.68.12.26, 185.68.12.27, 185.68.12.28
- sandbox: 185.68.14.10, 185.68.14.11, 185.68.14.12, 185.68.14.26, 185.68.14.27, 185.68.14.28

Do ręcznych testów możesz użyć publicznego punktu płatności PLN w sandboxie, opisanego w
[dokumentacji sandboxa PayU](https://developers.payu.com/europe/docs/testing/sandbox/).

Jeśli żądania płatności są przetwarzane asynchronicznie (`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_DSN` inny niż `sync://`),
ustaw `framework.router.default_uri` na publiczny adres sklepu, żeby adres powiadomień był generowany poprawnie.
Odrzucone powiadomienia nadal dostają HTTP 400, 404 lub 503, jak opisano niżej, bo są sprawdzane przed wysłaniem
żądania płatności. Błędy przy obsłudze przyjętego powiadomienia (API PayU niedostępne albo odrzuca dane dostępowe
pluginu, końcowy status zwrotu jeszcze niewidoczny w API PayU) dają HTTP 200 zamiast 5xx, więc PayU nie ponawia powiadomienia.
Messenger ponawia tylko te błędy (nie żądania płatności oznaczone jako nieudane), zgodnie z `retry_strategy` transportu
`payment_request`, a potem wysyła wiadomość do transportu błędów `payment_request_failed`. Domyślnie jest to `sync://`
(`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_FAILED_DSN`), który obsługuje wiadomość jeszcze raz zamiast ją zachować;
ustaw trwały transport, żeby nieudane wiadomości zostawały, i ponawiaj je poleceniem
`messenger:failed:retry --transport=payment_request_failed`. Pomaga też dłuższe `retry_strategy` dla `payment_request`.

Żądania do PayU (OAuth i REST API) mają limit bezczynności 15 sekund, ustawiony parametrem `refberg_payu.http_timeout`.
Aby go zmienić, ustaw parametr w konfiguracji aplikacji:

```yaml
parameters:
    refberg_payu.http_timeout: 30.0
```

### Tworzenie metody płatności poza panelem admina

Metoda płatności PayU tworzona w fixture'ach, migracjach lub kodzie musi mieć `usePayum` ustawione na `false`.
Sylius domyślnie ustawia `true`; formularz admina sam wyłącza tę opcję dla bramek bez fabryki Payum.
Przy `usePayum` ustawionym na `true` sklep przekazuje płatność do Payum zamiast do pluginu, więc strona płatności
kończy się błędem (Payum nie ma dla niej bramki), a Sylius nie szyfruje konfiguracji bramki.

Fixture (`sylius_fixtures`):

```yaml
sylius_fixtures:
    suites:
        default:
            fixtures:
                payment_method:
                    options:
                        custom:
                            payu:
                                code: PAYU
                                name: PayU
                                gatewayName: payu
                                gatewayFactory: !php/const Refberg\SyliusPayUPlugin\PayUGateway::FACTORY_NAME
                                gatewayConfig:
                                    !php/const Refberg\SyliusPayUPlugin\PayUGateway::CONFIG_ENVIRONMENT: sandbox
                                    !php/const Refberg\SyliusPayUPlugin\PayUGateway::CONFIG_POS_ID: '...'
                                    !php/const Refberg\SyliusPayUPlugin\PayUGateway::CONFIG_SECOND_KEY: '...'
                                    !php/const Refberg\SyliusPayUPlugin\PayUGateway::CONFIG_OAUTH_CLIENT_ID: '...'
                                    !php/const Refberg\SyliusPayUPlugin\PayUGateway::CONFIG_OAUTH_CLIENT_SECRET: '...'
                                usePayum: false
                                enabled: true
                                channels: [FASHION_WEB]
```

Kod, z serwisami `sylius.factory.payment_method` i `sylius.repository.payment_method`:

```php
use Refberg\SyliusPayUPlugin\PayUGateway;

$paymentMethod = $paymentMethodFactory->createWithGateway(PayUGateway::FACTORY_NAME);
$paymentMethod->setCode('PAYU');
$paymentMethod->setName('PayU');
$paymentMethod->addChannel($channel);

/** @var \Sylius\Bundle\PayumBundle\Model\GatewayConfigInterface $gatewayConfig */
$gatewayConfig = $paymentMethod->getGatewayConfig();
$gatewayConfig->setGatewayName('payu');
$gatewayConfig->setUsePayum(false);
$gatewayConfig->setConfig([
    PayUGateway::CONFIG_ENVIRONMENT => 'sandbox',
    PayUGateway::CONFIG_POS_ID => '...',
    PayUGateway::CONFIG_SECOND_KEY => '...',
    PayUGateway::CONFIG_OAUTH_CLIENT_ID => '...',
    PayUGateway::CONFIG_OAUTH_CLIENT_SECRET => '...',
]);

$paymentMethodRepository->add($paymentMethod);
```

## Jak to działa

### Sklep

1. Klient składa zamówienie i klika **Zapłać**. Plugin tworzy zamówienie w PayU i przekierowuje klienta do PayU.
2. Po płatności klient wraca do sklepu (`/order/after-pay/{hash}`). Plugin pyta API PayU o status zamówienia.
   Parametry dodane przez PayU do adresu powrotu (np. `error=501`) są ignorowane.
   Dopóki PayU przetwarza płatność, klient widzi stronę podziękowania, a płatność ma stan `processing` (nieopłacona).
3. PayU wysyła powiadomienie na `/payment-methods/{code}`. Płatność zostaje opłacona albo oznaczona jako nieudana
   na podstawie stanu zamówienia pobranego z API PayU.

Ponowne otwarcie strony płatności używa zamówienia PayU, które jest jeszcze nieopłacone (`NEW`), zamiast tworzyć nowe.
Gdy zamówienie PayU ma status `PENDING` albo `WAITING_FOR_CONFIRMATION`, **Zapłać** prowadzi na stronę podziękowania
(patrz [Reguły zmiany stanu płatności](#reguły-zmiany-stanu-płatności)).
Gdy powiadomienie albo sprawdzenie statusu wykaże, że to zamówienie PayU zostało opłacone lub anulowane, jego żądanie
płatności capture zostaje zakończone albo oznaczone jako nieudane, więc **Zapłać** tworzy nowe zamówienie PayU,
zamiast kierować klienta do zakończonego.

### API

Utwórz żądanie płatności dla złożonego zamówienia:

```http
POST /api/v2/shop/orders/{tokenValue}/payment-requests
Content-Type: application/ld+json

{
    "paymentId": 123,
    "paymentMethodCode": "PAYU",
    "payload": {"continue_url": "https://app.example/payment/return"}
}
```

`responseData.redirect_url` zawiera adres strony płatności PayU. `continue_url` jest opcjonalne, jeśli sklep jest zainstalowany.
Bez niego klient wraca na stronę after-pay sklepu. Bez sklepu żądanie capture bez `continue_url` kończy się błędem,
a PayU nie jest wywoływane.

Po powrocie klienta zapytaj o status:

```http
POST /api/v2/shop/orders/{tokenValue}/payment-requests
Content-Type: application/ld+json

{"paymentId": 123, "paymentMethodCode": "PAYU", "action": "status"}
```

`responseData.payment_state` zawiera stan płatności w Syliusie, a `responseData.payu_status` status zamówienia w PayU.

### Reguły zmiany stanu płatności

| Status zamówienia PayU                       | Płatność w Syliusie                                                        |
|----------------------------------------------|----------------------------------------------------------------------------|
| `NEW`                                        | bez zmian (`new`)                                                          |
| `PENDING`, `WAITING_FOR_CONFIRMATION`        | `processing`, tylko ze stanu `new` i tylko gdy płatność nadal ma metodę PayU |
| `COMPLETED`                                  | `completed`, jednokrotnie                                                  |
| `CANCELED`                                   | `failed`, tylko gdy żadne inne zamówienie PayU tej płatności nie jest otwarte, a płatność nadal ma metodę PayU |

Opłacona płatność nigdy nie wraca do wcześniejszego stanu. Jeśli zostanie opłacone drugie zamówienie PayU tej
samej płatności (np. klient ponowił płatność w innej karcie), zamówienie w Syliusie nie zostanie opłacone dwa razy.
Plugin zapisuje ostrzeżenie w szczegółach płatności (`refberg_payu.warnings`) i loguje komunikat krytyczny (`critical`)
na kanale `payu`. Tak samo jest z zamówieniem PayU opłaconym po tym, jak płatność w Syliusie stała się nieudana
albo została anulowana (ostrzeżenie `payment_completed_after_failure`). Taką płatność trzeba zwrócić ręcznie w panelu PayU.

Gdy zamówienie PayU opłaci płatność, plugin prosi PayU o anulowanie pozostałych otwartych zamówień PayU tej
płatności (najwyżej trzech najnowszych) i ponownie odczytuje ich status. Zamówienie już opłacone nie jest anulowane:
zostaje zapisane jako `duplicate_payment` i wymaga ręcznego zwrotu. Jeśli kwota lub waluta płatności zmieniła się od
utworzenia tego zamówienia albo PayU zwróci błąd, gdy plugin weryfikuje opłacone zamówienie, powstaje tylko błąd
w logu; takie zamówienie też wymaga ręcznego zwrotu. Błąd trafia do logu także wtedy, gdy anulowanie się nie uda,
nie zostanie potwierdzone albo nie było próbowane; plugin go nie powtarza, więc sprawdź te zamówienia w panelu PayU.
Gdy klient zaczął już opłacać pozostałe zamówienie (`PENDING`), PayU może potwierdzić anulowanie dopiero po kilku
sekundach (zaobserwowane w sandboxie PayU), więc zamówienie, które po przyjętym anulowaniu nadal jest `PENDING`, trafia
do logu jako ostrzeżenie, a nie błąd; jeśli pozostaje otwarte, sprawdź je w panelu PayU.
Od obu tych zasad jest jeden wyjątek: gdy szyfrowanie danych płatności w Syliusie jest wyłączone, pozostałe zamówienie
powstało inną metodą płatności, a w szczegółach płatności nadal ma status `NEW` (np. nie udało się odczytać jego statusu
albo nie zostało sprawdzone), przywrócenie opłaconej metody może wysłać żądanie anulowania tego zamówienia (ponownie),
nawet jeśli zostało opłacone. W sandboxie PayU takie żądanie nie zmieniło ani nie zwróciło opłaconego zamówienia.

Dopóki płatność ma stan `processing`, Sylius nie pozwala klientowi zmienić jej metody w sklepie ani przez API:
strona zamówienia w sklepie nie pokazuje wyboru metody płatności, **Zapłać** prowadzi na stronę podziękowania,
a `PATCH /api/v2/shop/orders/{tokenValue}/payments/{paymentId}` kończy się błędem HTTP 500 z rdzenia Syliusa
(`Assert::same` w `PaymentMethodChanger`), a nie błędem 4xx. API nadal przyjmuje
`POST /api/v2/shop/orders/{tokenValue}/payment-requests` z inną metodą płatności dla płatności `processing`,
bo rdzeń Syliusa tego nie blokuje. Capture PayU odrzuca płatność, która nie ma stanu `new`, ale bramka innej metody
może ją obsłużyć; plugin zostawia tę decyzję Syliusowi. Gdy PayU potem anuluje zamówienie,
płatność staje się nieudana, a Sylius dodaje do zamówienia nową płatność, więc klient może zapłacić ponownie.

Jeśli płatność ma jeszcze inne otwarte zamówienie PayU o statusie `NEW` (np. nie powiodła się prośba do PayU
o anulowanie przy zmianie metody płatności), a PayU anuluje zamówienie `PENDING`, płatność zostaje w stanie
`processing`, dopóki tamto zamówienie nie zostanie anulowane albo nie wygaśnie, albo administrator nie zmieni
stanu płatności.

Gdy klient zmieni metodę płatności, a zamówienie PayU ma jeszcze status `NEW`, Sylius anuluje żądanie płatności capture,
a plugin prosi PayU o anulowanie tego zamówienia. Odpowiedź trafia tylko do logu: PayU odpowiada sukcesem także dla
zamówienia, którego nie anulowało, więc status zamówienia zmienia dopiero powiadomienie, sprawdzenie statusu albo
odczyt po opłaceniu płatności innym zamówieniem PayU (patrz wyżej).
Zamówienie `CANCELED` płatności, która ma już metodę spoza PayU, nie oznacza płatności jako nieudanej.

Płatność przechodzi w stan `processing` dopiero, gdy plugin pozna status `PENDING`. Jeśli klient zacznie płacić w PayU,
gdy zamówienie ma jeszcze lokalnie status `NEW`, i zmieni metodę, zanim dotrze powiadomienie `PENDING` albo sprawdzenie
statusu, zmiana przejdzie. Późniejszy `PENDING` nie przenosi tej płatności w stan `processing`, bo nie ma ona już metody
PayU, więc strona **Zapłać** w sklepie płaci inną metodą bez sprawdzania PayU. Jeśli obie płatności się powiodą, płatność PayU
dostaje ostrzeżenie `payment_completed_after_failure` albo `paid_with_previous_payment_method` (patrz wyżej);
nadmiarową płatność trzeba zwrócić ręcznie.

Jeśli klient po przekierowaniu do PayU zmieni w zamówieniu metodę płatności, zamówienie PayU utworzone przed zmianą
nadal należy do płatności. Można je opłacić tylko wtedy, gdy nie zostało anulowane: w chwili zmiany nie miało
lokalnie statusu `NEW` (więc plugin nie prosił PayU o anulowanie) albo PayU go nie anulowało. Płatność opłaca powiadomienie albo sprawdzenie statusu (powrót klienta
z PayU lub żądanie płatności `status` przez API), gdy API PayU potwierdzi opłacenie zamówienia; plugin przywraca
w płatności opłaconą metodę PayU, zapisuje ostrzeżenie `paid_with_previous_payment_method` i loguje ostrzeżenie.
Dzięki temu zwroty tej płatności z Syliusa trafiają do PayU. Sprawdzenie statusu odczytuje każde zamówienie PayU
z danymi dostępowymi metody PayU, która je utworzyła (zapisywanej w szczegółach płatności od wersji 1.1).
Zamówienia sprzed wersji 1.1 i zamówienia, których metodę usunięto, są odczytywane z metodą żądania płatności.
Zamówienie, którego metoda nie jest już skonfigurowaną metodą PayU (niepełne ustawienia albo inna bramka), jest
pomijane z ostrzeżeniem w logu, a pozostałe zamówienia są sprawdzane dalej.

Płatność anulowana w Syliusie, zanim stare zamówienie PayU zostanie opłacone, ma nadal nową metodę, więc anulowanie
może do tego zamówienia nie trafić:

- Inna metoda PayU: każde zamówienie PayU jest anulowane z danymi dostępowymi metody PayU, która je utworzyła.
  Zamówienia sprzed wersji 1.1, które nie mają zapisanej tej metody, i zamówienia, których metodę usunięto, są
  anulowane z danymi nowej metody; dla zamówienia z innego POS PayU powinno to odrzucić. Gdy PayU odrzuci anulowanie
  albo metoda, która utworzyła zamówienie, nie jest już skonfigurowaną metodą PayU (niepełne ustawienia albo inna
  bramka), to zamówienie nie jest anulowane, a błąd trafia do logu; pozostałe zamówienia są anulowane, a żądanie jest
  oznaczane jako nieudane.
- Metoda spoza PayU: anulowanie nie trafia do PayU. Stare zamówienie PayU zostaje otwarte, chyba że zostało anulowane
  przy zmianie metody (patrz wyżej); jeśli klient je opłaci,
  płatność pozostaje anulowana i dostaje ostrzeżenie `payment_completed_after_failure`.

Gdy anulowanie nie trafi do zamówienia, zwrot lub anulowanie trzeba zrobić w panelu PayU.

Powiadomienia bez podpisu lub z błędnym podpisem dostają odpowiedź HTTP 400 i nie są zapisywane. Powiadomienia
dotyczące nieznanych zamówień dostają HTTP 404. Gdy metoda płatności PayU nie jest skonfigurowana, endpoint odpowiada HTTP 503. Gdy API PayU jest niedostępne albo odrzuca dane dostępowe pluginu
(HTTP 401/403), endpoint odpowiada HTTP 5xx, więc PayU ponowi powiadomienie później.

### Zwroty

Kliknij **Zwrot** przy opłaconej płatności PayU w panelu admina. Plugin zleca w PayU pełny zwrot
(`extRefundId` to identyfikator żądania płatności, więc ponownie dostarczone żądanie nie tworzy drugiego zwrotu).
Końcowy status zwrotu jest zapisywany w szczegółach płatności.

Po weryfikacji podpisu powiadomienia o zwrocie plugin odczytuje zwrot z API PayU
(`GET /api/v2_1/orders/{orderId}/refunds`) i stamtąd bierze jego status, kwotę i walutę, a nie z treści powiadomienia.
Jeśli API nie zwraca tego zwrotu dla zamówienia w walucie płatności, żądanie powiadomienia zostaje oznaczone
jako nieudane i nic się nie zmienia. Gdy powiadomienie podaje końcowy status zwrotu, którego API jeszcze nie pokazuje,
endpoint odpowiada HTTP 5xx i nic nie zmienia, więc PayU ponowi powiadomienie później.

Zwroty zlecone wcześniej w panelu PayU (poza anulowanymi) są odejmowane od kwoty zwrotu. Gdy pokrywają całą
płatność, plugin nie wywołuje PayU i oznacza żądanie zwrotu jako zakończone.

Odejmowane są też zwroty z panelu, które są jeszcze w toku. Jeśli PayU anuluje taki zwrot już po zwrocie z Syliusa,
klient dostaje tylko kwotę wysłaną do PayU (nic, gdy zwroty z panelu pokrywały całą płatność). Płatność zostaje
`refunded`, a plugin loguje błąd; resztę trzeba zwrócić ręcznie w panelu PayU.

Sylius oznacza płatność jako zwróconą od razu, zanim PayU potwierdzi zwrot. Jeśli PayU odrzuci zwrot, żądanie
zwrotu zostaje oznaczone jako nieudane i zapisywany jest błąd w logu. Wtedy zwrot trzeba obsłużyć w panelu PayU.
Sylius nie ponawia nieudanego żądania automatycznie, także gdy PayU było niedostępne (timeout, HTTP 5xx).

Jeśli powiadomienie PayU zmieniło stan płatności po jej wczytaniu (np. pełny zwrot zlecony w panelu PayU), stan
zapisany przez powiadomienie zostaje: zwrot albo kończy się bez wywołania PayU, bo powiadomienie już zapisało zwrot,
albo kończy się wyjątkiem `Doctrine\ORM\OptimisticLockException` (HTTP 409 w API, strona błędu w panelu
administracyjnym) bez zapisu czegokolwiek; odśwież stronę i sprawdź płatność ponownie.

### Anulowanie

Gdy płatność PayU zostanie anulowana w Syliusie (np. razem z zamówieniem), plugin anuluje w PayU wszystkie
zamówienia tej płatności, które mogą jeszcze zostać opłacone (`DELETE /api/v2_1/orders/{orderId}`), a potem odczytuje
zamówienie, bo PayU przyjmuje anulowanie także zamówienia już opłaconego. Jeśli PayU odmówi anulowania albo zamówienie
nie jest potem ani `CANCELED`, ani `PENDING` (np. zostało już opłacone), żądanie anulowania jest oznaczane jako nieudane i zapisywany
jest błąd w logu. Późniejsze powiadomienie COMPLETED zostaje zapisane jako ostrzeżenie, a płatność nie zostaje opłacona.
Sylius nie ponawia nieudanego żądania anulowania automatycznie, także gdy PayU było niedostępne (timeout, HTTP 5xx);
sprawdź wtedy zamówienie w panelu PayU.

PayU może potwierdzić anulowanie zamówienia `PENDING` dopiero po kilku sekundach (zaobserwowane w sandboxie PayU).
Żądanie anulowania zostaje wtedy w stanie `processing`, a do logu trafia ostrzeżenie, chyba że nie udało się anulować
innego zamówienia PayU tej płatności: wtedy żądanie od razu jest oznaczane jako nieudane. Żądanie `processing` zamyka
późniejsze powiadomienie albo sprawdzenie statusu: jako zakończone, gdy PayU anulowało zamówienie, a jako nieudane, gdy
zostało ono opłacone (zwróć je ręcznie w panelu PayU). Jeśli kwota lub waluta płatności zmieniła się od utworzenia
zamówienia PayU, powiadomienie albo sprawdzenie statusu zapisuje tylko błąd w logu, a żądanie pozostaje w stanie
`processing`. Jeśli żądanie pozostaje w stanie `processing`, sprawdź zamówienie w panelu PayU.

Jeśli powiadomienie PayU zmieniło stan płatności po jej wczytaniu (np. COMPLETED albo PENDING, które przenosi ją
z `new` do `processing`), anulowanie kończy się wyjątkiem `Doctrine\ORM\OptimisticLockException` (HTTP 409 w API,
strona błędu w panelu administracyjnym) i nic nie zostaje zapisane, więc np. opłacona płatność nie zostaje nadpisana
jako anulowana; odśwież stronę i zdecyduj ponownie (np. zwróć płatność). Komenda `sylius:cancel-unpaid-orders`
przerywa się na tym wyjątku; część zamówień bieżącej paczki anulowanych przed nim może być już zapisana, pozostałe
(w tym zamówienie z konfliktem) nie, a następne uruchomienie je dokończy. Przed tym uruchomieniem chroni zamówienie dopiero
opłacona płatność (COMPLETED): przy płatności tylko w stanie `processing` (PENDING) zamówienie zostaje
w `awaiting_payment`, więc następne uruchomienie anuluje je razem z zamówieniem w PayU.

### Zwroty zlecone w panelu PayU

Podpisane powiadomienie o zwrocie, którego nie zlecił Sylius, jest zapisywane w szczegółach płatności, chyba że
kwota zwrotu odczytana z API PayU jest większa niż płatność.
Gdy zakończone zwroty pokryją całą kwotę płatności, płatność przechodzi w stan `refunded`, a do PayU nie jest
wysyłany kolejny zwrot. Zwroty częściowe są widoczne tylko w szczegółach płatności, bo Sylius nie ma dla nich stanu.

## Bezpieczeństwo

- Sekrety są przechowywane w konfiguracji bramki, którą Sylius szyfruje.
- Zwroty trafiają do PayU tylko dla płatności już zwróconej w Syliusie, więc nie da się ich wywołać przez shop API.
- Anulowania trafiają do PayU tylko wtedy, gdy płatność zostanie anulowana w Syliusie, gdy metoda płatności zmieni się,
  a zamówienie PayU ma jeszcze status `NEW`, albo dla pozostałych otwartych zamówień PayU płatności, gdy API PayU
  potwierdzi opłacenie jednego z jej zamówień.
- Sekrety i tokeny OAuth nigdy nie trafiają do logów ani do danych żądań płatności.
  Komunikaty wyjątków zawierają tylko kody HTTP i kody statusu PayU. Poprzedni wyjątek może dodać
  błąd sieci lub JSON z adresem URL albo kod metody płatności i nazwę brakującego lub błędnego ustawienia.
- Token OAuth jest przechowywany w puli cache `refberg_payu.cache` (domyślnie `cache.app`) do chwili tuż przed wygaśnięciem.
- Ruch do PayU przechodzi przez serwis `refberg_payu.http_client` (alias `http_client`).
  Można go nadpisać, np. aby użyć proxy.

## Rozszerzanie

Poniższe serwisy są zarejestrowane pod swoim interfejsem. Dekoruj lub podmieniaj je po interfejsie:

| Identyfikator serwisu                                               | Odpowiedzialność                                     |
|---------------------------------------------------------------------|------------------------------------------------------|
| `Refberg\SyliusPayUPlugin\Api\AccessTokenProviderInterface`         | token OAuth do API PayU                              |
| `Refberg\SyliusPayUPlugin\Api\PayUClientInterface`                  | wywołania REST API PayU                              |
| `Refberg\SyliusPayUPlugin\Api\PayURefundReaderInterface`            | odczyt zwrotów zamówienia PayU                       |
| `Refberg\SyliusPayUPlugin\Config\CredentialsResolverInterface`      | dane dostępowe PayU z konfiguracji bramki            |
| `Refberg\SyliusPayUPlugin\Signature\SignatureVerifierInterface`     | weryfikacja nagłówka `OpenPayu-Signature`            |
| `Refberg\SyliusPayUPlugin\Notification\NotificationParserInterface` | parsowanie podpisanych powiadomień                   |
| `Refberg\SyliusPayUPlugin\Order\OrderRequestFactoryInterface`       | treść żądania utworzenia zamówienia PayU             |
| `Refberg\SyliusPayUPlugin\Order\ExtOrderIdGeneratorInterface`       | wartości `extOrderId`                                |
| `Refberg\SyliusPayUPlugin\Order\PayUOrderValidatorInterface`        | zgodność zamówienia PayU z płatnością Sylius         |
| `Refberg\SyliusPayUPlugin\Payment\PaymentLockerInterface`           | blokada płatności                                    |
| `Refberg\SyliusPayUPlugin\Payment\PaymentStateApplierInterface`     | zmiana stanu płatności                               |
| `Refberg\SyliusPayUPlugin\Payment\PaymentSynchronizerInterface`     | pobranie, sprawdzenie i zastosowanie zamówienia PayU |

`PayURefundReaderInterface` to osobny serwis (również `PayUClient`), więc dekorator lub podmiana
`PayUClientInterface` nie zmienia odczytu zwrotów; gdy trzeba, dekoruj oba.

Na przykład zmiana formatu `extOrderId`:

```yaml
services:
    App\Payment\ExtOrderIdGenerator:
        decorates: Refberg\SyliusPayUPlugin\Order\ExtOrderIdGeneratorInterface
        arguments: ['@.inner']
```

`extractPaymentId()` musi odczytać ID płatności z każdej wartości zwróconej przez `generate()`,
bo po nim powiadomienia są przypisywane do płatności.

## Rozwój

```bash
composer install
vendor/bin/ecs check
vendor/bin/rector process --dry-run
vendor/bin/composer-dependency-analyser
APP_ENV=test vendor/bin/console cache:warmup   # PHPStan korzysta ze skompilowanego kontenera testowego
vendor/bin/phpstan analyse
vendor/bin/phpunit --testsuite=unit
```

PHPStan działa na poziomie max z regułami strict, deprecation, Doctrine, Symfony i PHPUnit. CI sprawdza też
`composer normalize` i `composer audit` oraz uruchamia testy mutacyjne Infection (PHP 8.3+, `infection.json5`).

Testy integracyjne uruchamiają aplikację testową Syliusa na MySQL:

```bash
docker run -d --name payu-mysql -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -p 3306:3306 mysql:8.0
APP_ENV=test vendor/bin/console doctrine:database:create
APP_ENV=test vendor/bin/console doctrine:schema:create
vendor/bin/phpunit --testsuite=integration
```

Testy nigdy nie łączą się z PayU. Wszystkie żądania trafiają do działającej w pamięci atrapy sandboxa PayU
(`tests/Support/FakePayU.php`), która odrzuca każdy inny host. Testy obejmują powiadomienia podpisane,
zduplikowane, w złej kolejności oraz sfałszowane.

### Testy na sandboxie PayU

`tests/Sandbox` przechodzi cały proces na prawdziwym sandboxie PayU: płatność w sklepie, zapłatę na stronie PayU
(zaakceptowaną i odrzuconą, przez symulator dostawcy), sprawdzenie statusu, zwrot i anulowanie. Te testy nie są
częścią CI i są pomijane, dopóki ich nie włączysz. Dane dostępowe są czytane tylko ze zmiennych środowiskowych;
możesz użyć publicznego punktu płatności z [dokumentacji sandboxa PayU](https://developers.payu.com/europe/docs/testing/sandbox/).

```bash
npm install playwright && npx playwright install chromium
PAYU_SANDBOX=1 PAYU_SANDBOX_POS_ID=... PAYU_SANDBOX_SECOND_KEY=... \
PAYU_SANDBOX_CLIENT_ID=... PAYU_SANDBOX_CLIENT_SECRET=... \
vendor/bin/phpunit --testsuite=sandbox
```

PayU nie dostarczy powiadomień na komputer lokalny, więc te testy odczytują stan płatności z API PayU.
Dostarczanie powiadomień sprawdzisz, uruchamiając sklep pod publicznym adresem (np. przez tunel).

## Licencja

MIT, zobacz [LICENSE](LICENSE).
