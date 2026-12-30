# ADR 0110 — Energy and its cost

- **Status** Accepted for 1.1.0-beta.19 on 2026-12-29. Written before any extension that sends these figures
  was run against a vendor's device.

## 1. One source per device

Extensions (ADR 0109) already send figures in `kwh` and `watt`. The panel uses one of them per device:

1. `energy.consumed_kwh`, a cumulative meter of the AC input. The result is **measured**.
2. Otherwise `power.input_watts`, the AC input power. The result is **estimated**.

An administrator can choose another figure of the device, or none, on *Energy*. A chassis total and its
power supplies are never added up: only the chosen figure counts. The panel knows no extension by name.

A device that is fed by a metered outlet and has a meter of its own counts twice when both are used. The panel
cannot see that, so the page says it and the administrator sets one of them to *None*.

## 2. Accounting with the reading

`EnergyRecorder` runs in the transaction that stores a reading while the device's row is locked. The previous
value is kept in columns of the device, never in the extension's private state. A reading that is not newer
than the previous one changes nothing.

- **Meter**: the difference of two values. A lower value is a reset, which adds nothing.
- **Power**: the mean of two values times the time between them.
- **Gap**: a pause of more than three reading intervals. Power adds nothing over it. A meter's difference
  counts, spread evenly over the time, and is marked as uncertain.
- **Boundary**: another figure, unit, extension version or device address starts anew.

`energy_hours` holds one row per device, hour and method, cut at the hour and at local midnight, which in some
time zones lies inside an hour. Amounts are whole numbers of 1/(7.2 × 10¹⁵) kWh stored as text, so that no
rounding adds up and SQLite and MariaDB agree. Rows are kept for 24 months.

Days are cut in the time zone of the panel at the time of the reading. After that time zone is changed, older
rows keep their cuts, so a day in the past may be off by part of an hour.

## 3. Tariffs

`energy_tariffs` belongs to a location or a node and applies from local midnight of its date. A node's rate
replaces that of its location from its own date on. It has a currency, a price per kWh, VAT, whether the
price includes VAT, and a billing day (1 to 28).

- Each hour keeps the node and the location the device stood at. Moving a device leaves its earlier hours, their
  price and the node they count for alone.
- Costs are not stored. They are worked out from the hours and the rates of their time, so a new rate leaves
  earlier hours alone.
- Changing or deleting a rate that has applied changes past costs. It needs a confirmation. Every
  change is in the activity log.
- Prices are applied to exact fractions (`brick/math`, already installed with the framework). A total is
  rounded once, to two places. Because each total is rounded for itself, days may differ from their month by
  a cent.
- Currencies are never added. Hours without a rate are shown as unpriced.

## 4. What is shown

*Energy* shows a period of at most 24 months: consumption, net, VAT and gross per currency, the days, and
each device with its source, quality flags and **coverage**, the share of the elapsed time with figures. The
month is projected only from 80 % coverage. A node shows its month, and the *Energy* report has a line per
device, day and currency as CSV.

`energy.view` and `energy.manage` are permissions of their own, because prices are business data. The
report needs `energy.view` besides the permissions of the reports. Everything follows the resource scope.

## 5. Not included

Cooling, losses of a UPS, fixed fees, demand charges and tariffs by time of day. The figures are no invoice.
Consumption is not divided among servers, and the panel writes nothing to a device.
