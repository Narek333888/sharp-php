# Shared pricing: one C# library, a .NET app and a PHP app

The pricing rules of a shop are written once, in C#, in `Pricing/`: a discount by customer tier, a coupon, VAT, with
`decimal` arithmetic and .NET's rounding. Two apps use them:

| Directory | What it is | How it uses `Pricing/` |
|---|---|---|
| `Pricing/` | a .NET class library (`Pricing.csproj`, `*.cs`) | |
| `dotnet/` | the back office: a .NET console app | a `ProjectReference` to `Pricing.csproj`; .NET builds the library |
| `php/` | the shop: plain PHP | `"source": ["../Pricing"]` in `composer.json`; SharpPHP compiles the library to PHP |

Both apps price the same carts and print the same lines, to the cent: [`expected.txt`](expected.txt) is the output of
the .NET app, and SharpPHP's test suite (`tests/SharedCodeTest.php`) checks that the PHP app prints it.

## Run it

```bash
cd dotnet && dotnet run        # .NET 10 SDK
cd php && composer install && php index.php
```

```text
subtotal 28.75, discount 0.00, VAT 5.75, total 34.50
subtotal 28.75, discount 1.44, VAT 5.46, total 32.77
subtotal 28.75, discount 12.88, VAT 3.17, total 19.04
subtotal 50.00, discount 5.00, VAT 3.15, total 48.15
A cart needs at least one item. (Parameter 'items')
The VAT rate must be between 0 and 1. (Parameter 'vatRate')
```

## What to look at

- `php/index.php` calls the C# classes as PHP classes: `new PriceCalculator()`, `->quoteFor($cart, CustomerTier::Gold,
  'save10')`. It passes prices as strings (`'12.50'`, as a database returns them); SharpPHP turns them into exact
  decimals. It catches the library's `ArgumentException`, whose message is .NET's.
- The first build compiles `Pricing/*.cs` into `php/var/sharp`; a change of a `.cs` file rebuilds it on the next run.
  `Pricing/bin` and `Pricing/obj` (what .NET builds) are not sources.
- `vendor/bin/sharp check` in `php/` reports, in CI, a change of the library that SharpPHP cannot compile.
