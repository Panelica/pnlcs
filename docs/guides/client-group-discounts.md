# Client Group Discounts

A client group gives its clients a discount. It comes off every invoice as a
line of its own, so the customer sees what they were given and tax is worked
out on what they actually pay. The basket quotes the same figure before the
order is placed.

Set it under **Setup → Client Groups**, in the group's **Discount %** field,
and put a client in the group from the client's profile.

## A different discount by product group

The general discount comes off everything the group's clients buy. When that
is too much for some products, or when the discount is meant for one line of
products only, give the group a discount of its own on single product groups,
in **Discount % by product group** of the same form:

| The field of a product group | What its products are charged |
|---|---|
| Empty | The group's general discount |
| A number | That discount, in place of the general one |
| `0` | Full price, whatever the general discount is |

Two common cases:

- **A discount on one line of products only.** Leave the general discount at
  `0` and enter the percentage on that product group: resellers get 20% on
  licences and pay everything else in full.
- **A discount on everything but some products.** Set the general discount
  and enter `0` on the product groups sold at cost.

## Which discount a line takes

| Invoice line | Discount |
|---|---|
| A service, its setup fee and its usage charges | The one of the product group of the service's product |
| An addon | The one of the product group of the service it belongs to |
| An upgrade | The one of the product group of the product moved to |
| A domain, a manual line, anything that belongs to no product | The general discount |

Lines that take different discounts get a discount line each, and a discount
line for every VAT rate it covers, so the tax of each rate falls by the
discount given on it.

## A discount that grows by volume

The discount on a product group can have steps: 10% from the first licence,
20% from the tenth, 30% from the twentieth. Next to the percentage of the
product group, choose what the steps count and write them as
`threshold=percent`, separated by commas:

```
1=10, 10=20, 20=30
```

Below the first step the percentage of the product group applies (leave it
empty or at `0` for no discount until the first step is reached).

| The steps count | What is measured | When the step changes |
|---|---|---|
| **By active products** | The client's active services of that product group that have a price | At the next invoice. The product that reaches a threshold is already charged at the new rate, in the basket and on its invoice |
| **By amount invoiced last month** | What was invoiced to the client in that product group in the last full calendar month | On the first day of each month, for the whole month |
| **By amount invoiced in the last 12 months** | The same, over the last twelve full calendar months | On the first day of each month, for the whole month |

What counts:

- **Products**: active services with a price. Free services (a trial),
  suspended, cancelled and terminated ones do not count, nor do the products
  of other product groups.
- **Invoiced amount**: the lines of that product group as the invoices wrote
  them, before discounts and tax settings are applied to the total. Drafts,
  cancelled and refunded invoices and credit notes are left out; a proforma
  counts once its invoice is issued. An invoice counts from its date, paid or
  not.

The step is read when an invoice is written: an invoice already issued is
never recalculated when the client later moves up or down a step.

A top-up of the account balance is never discounted. An invoice that already
carries a discount line is left as it is.
