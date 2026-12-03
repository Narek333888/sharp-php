using Shop.Pricing;

// The back office (.NET): the same carts as php/index.php, and the same output.
var calculator = new PriceCalculator();
var cart = new List<LineItem> { new("BOOK-1", 12.50m, 2), new("PEN-7", 1.15m, 3), new("BAG-2", 0.1m, 3) };

Console.WriteLine(calculator.QuoteFor(cart, CustomerTier.Regular));
Console.WriteLine(calculator.QuoteFor(cart, CustomerTier.Silver));
Console.WriteLine(calculator.QuoteFor(cart, CustomerTier.Gold, "save10"));
Console.WriteLine(new PriceCalculator(0.07m).QuoteFor([new LineItem("CHAIR", 49.995m, 1)], CustomerTier.Gold));

try
{
    calculator.QuoteFor([], CustomerTier.Gold);
}
catch (ArgumentException e)
{
    Console.WriteLine(e.Message);
}

try
{
    new PriceCalculator(1.5m);
}
catch (ArgumentOutOfRangeException e)
{
    Console.WriteLine(e.Message);
}
