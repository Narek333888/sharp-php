using System.Globalization;

namespace Shop.Pricing;

/// <summary>The prices of a cart, as the shop (PHP) and the back office (.NET) both show them.</summary>
public record Quote(decimal Subtotal, decimal Discount, decimal Vat, decimal Total)
{
    public override string ToString() =>
        $"subtotal {Amount(Subtotal)}, discount {Amount(Discount)}, VAT {Amount(Vat)}, total {Amount(Total)}";

    private static string Amount(decimal value) => value.ToString("0.00", CultureInfo.InvariantCulture);
}
