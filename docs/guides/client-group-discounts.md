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

A top-up of the account balance is never discounted. An invoice that already
carries a discount line is left as it is.
