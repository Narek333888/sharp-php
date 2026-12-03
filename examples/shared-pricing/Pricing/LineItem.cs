namespace Shop.Pricing;

/// <summary>A line of a cart: a product, its unit price and how many.</summary>
public record LineItem(string Sku, decimal UnitPrice, int Quantity);

/// <summary>What a customer has earned: the discount of their tier.</summary>
public enum CustomerTier
{
    Regular,
    Silver,
    Gold,
}
