# Energy and cost

*Monitoring → Energy* shows what your devices consumed and what it costs. It needs an
[extension](extensions.md) whose devices report an energy meter or their input power.
Decisions: [ADR 0110](../adr/0110-energy-and-cost.md).

## Set it up

1. Add the device to its extension and give it a node or a location.
2. Open *Energy*. After two readings the device has figures.
3. Look at *Energy source*. *Automatic* takes the meter when there is one, otherwise the input power. Choose
   another figure if the device names it differently.
4. Set the source to *None* for a device whose supply is already counted elsewhere, for example by a metered
   power strip.
5. Under *Tariffs*, add a price for the location. A node with a contract of its own gets its own tariff.

Each tariff applies from its date on. To change the price, **add** a tariff with the new date. Editing an old one
changes the costs of the past, so the panel asks first.

A device you move takes its new place from the next hour on. What it consumed before stays with the old node and
its price.

## Read it

| Shown | Meaning |
|---|---|
| Measured | From a meter |
| Estimated | Worked out from the input power between two readings |
| Coverage | The share of the elapsed time with figures. At 50 %, half of the consumption may be missing |
| Gap | No reading for more than three intervals. Power counts nothing for that time |
| Uncertain allocation | The meter ran on during a gap. The total is right, the split over the hours is not known |
| Counter reset | The meter went back. What was consumed around that moment is missing |
| Unpriced | No tariff applied at that time |

The projection of the month appears from 80 % coverage. Two currencies are never added up.

Example: 350 W for a day at 9.90 per kWh plus 20 % VAT is 8.40 kWh, 83.16 net, 16.63 VAT and 99.79 gross.

These figures are not your invoice: cooling, UPS losses, fixed fees and prices by time of day are not in them.

*Reports → Energy* has a line per device and day of a month, also as CSV. Hours are kept for 24 months.

## Who may see it

`View energy and cost` opens the page, the line on a node and the report. `Manage energy sources and tariffs`
changes sources and tariffs. *System administrator* has both, *Read only* and *Auditor* may look.
