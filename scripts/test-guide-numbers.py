"""Recalculate the figures in the rent-or-buy guide and check that the page shows them.

When the market data changes, update the inputs here and the text of the guide together.
"""
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[1]
AREA = 50
PRICE = 17089 * AREA          # NBP, resale market, Q3 2026
RENT = 78 * AREA              # Rentier.io, median asking rent, November 2026
RATE = 0.059                  # median of the fixed rates in the December 2026 ranking
DOWN = 0.20
YEARS = 30
OWNER = 350                   # assumed: repairs, repair fund, insurance
RENT_GROWTH = 0.025           # assumed, also used for the owner's costs
SAVINGS = 0.03                # assumed net return on savings
SALE_COST = 0.02              # assumed cost of selling


def payment(rate):
    month = rate / 12
    return LOAN * month / (1 - (1 + month) ** (-YEARS * 12))


LOAN = PRICE * (1 - DOWN)
PAYMENT = payment(RATE)
PCC = PRICE * 0.02
NOTARY = (1010 + 0.004 * (PRICE - 60000)) / 2 * 1.23
FEES = PCC + NOTARY + 400 + 19  # two court entries and the tax on the mortgage


def buyer_minus_renter(years, growth):
    """Buyer's equity after a sale minus the savings of a renter who invests the difference."""
    balance, savings, rent, owner = LOAN, PRICE * DOWN + FEES, RENT, OWNER
    for month in range(years * 12):
        if month and month % 12 == 0:
            rent *= 1 + RENT_GROWTH
            owner *= 1 + RENT_GROWTH
        balance += balance * RATE / 12 - PAYMENT
        savings = savings * (1 + SAVINGS / 12) + PAYMENT + owner - rent
    return PRICE * (1 + growth) ** years * (1 - SALE_COST) - balance - savings


def zl(value, step=1):
    return f'{round(value / step) * step:,}'.replace(',', ' ')


def expected():
    values = {
        'price': zl(PRICE), 'rent': zl(RENT), 'loan': zl(LOAN), 'down payment': zl(PRICE * DOWN),
        'instalment': zl(PAYMENT, 10), 'first interest': zl(LOAN * RATE / 12, 10),
        'first capital': zl(PAYMENT - LOAN * RATE / 12, 10), 'owner per month': zl(PAYMENT + OWNER, 10),
        'instalment at 5.5%': zl(payment(0.055), 10), 'instalment at 6.5%': zl(payment(0.065), 10),
        'PCC': zl(PCC), 'notary': zl(NOTARY, 10), 'cash needed': zl(PRICE * DOWN + FEES, 1000),
        'cash needed without PCC': zl(PRICE * DOWN + FEES - PCC, 1000),
    }
    for growth in (-0.02, 0, 0.02, 0.03):
        for years in (3, 5, 10):
            value = round(buyer_minus_renter(years, growth) / 1000)
            values[f'{growth:+.0%} after {years} years'] = f'{"+" if value > 0 else "−"}{abs(value)}'
    return values


if __name__ == '__main__':
    html = (ROOT / 'najem-czy-zakup-mieszkania-warszawa/index.html').read_text()
    text = re.sub(r'<[^>]+>', ' ', html).replace('&nbsp;', ' ').replace('\u00a0', ' ')
    missing = {name: value for name, value in expected().items() if not re.search(rf'(?<!\d){re.escape(value)}(?!\d)', text)}
    assert not missing, f'Not on the page: {missing}'
    print(f'Checked {len(expected())} figures in the rent-or-buy guide.')
