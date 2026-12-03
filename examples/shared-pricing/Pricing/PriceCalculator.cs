namespace Shop.Pricing;

/// <summary>
/// The pricing rules of the shop: a discount by customer tier (rounded to even cents), a coupon, and VAT (rounded
/// half away from zero). Written once in C#: .NET runs it in the back office, SharpPHP compiles it for the PHP shop.
/// </summary>
public sealed class PriceCalculator
{
    private static readonly Dictionary<CustomerTier, decimal> TierDiscount = new()
    {
        [CustomerTier.Regular] = 0m,
        [CustomerTier.Silver] = 0.05m,
        [CustomerTier.Gold] = 0.10m,
    };

    public PriceCalculator(decimal vatRate = 0.20m)
    {
        if (vatRate is < 0m or > 1m)
        {
            throw new ArgumentOutOfRangeException(nameof(vatRate), "The VAT rate must be between 0 and 1.");
        }
        VatRate = vatRate;
    }

    public decimal VatRate { get; }

    public Quote QuoteFor(IEnumerable<LineItem> items, CustomerTier tier, string? coupon = null)
    {
        var lines = items.ToList();
        if (lines.Count == 0)
        {
            throw new ArgumentException("A cart needs at least one item.", nameof(items));
        }
        var invalid = lines.FirstOrDefault(line => line.Quantity <= 0 || line.UnitPrice < 0m);
        if (invalid is not null)
        {
            throw new ArgumentException($"Invalid line: {invalid.Sku}.", nameof(items));
        }

        decimal subtotal = lines.Sum(line => line.UnitPrice * line.Quantity);
        decimal discount = Math.Round(subtotal * TierDiscount[tier], 2, MidpointRounding.ToEven);
        if (string.Equals(coupon, "SAVE10", StringComparison.OrdinalIgnoreCase))
        {
            discount += 10m;
        }
        discount = Math.Min(discount, subtotal);
        decimal net = subtotal - discount;
        decimal vat = Math.Round(net * VatRate, 2, MidpointRounding.AwayFromZero);

        return new Quote(subtotal, discount, vat, net + vat);
    }
}
