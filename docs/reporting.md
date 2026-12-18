# Detailed reporting

The reporting feature is tracked in
[GitHub issue #611](https://github.com/dfiore1230/planify/issues/611). Its
first release is intended for web, iOS and Android, using the same server-side
definitions and authorization.

## Confirmed scope

- Per-event reports and aggregates over only the events the signed-in user may
  manage. Global reports require the global orders permission or administrator
  access.
- Ticket sales and revenue, refunds and order status, attendance, and ticket
  capacity/sell-through. Conversion analytics are deferred; the current
  site-wide Google Analytics tag does not provide event-level reporting data
  to Planify.
- Show gross paid sales, actual refunds and net after refunds separately.
  Exclude unpaid, cancelled and expired sales from gross paid sales. Do not
  estimate processor fees or payouts, or sum unlike currencies.
- Show scanned ticket entries separately from manual guest check-in records.
  The two data sources may overlap and must not be added together as unique
  attendees. Ticket-type and order-status filters apply to ticket scans, but
  manual guest check-ins have no ticket/order association and remain
  event-wide.
- Filters include preset/custom dates, event, ticket type, order/payment
  status and scan/manual check-in status. Authorized order detail can be
  exported to CSV or XLSX. Mobile should share exports through the platform
  share sheet.
- Use the event timezone for an individual event and the signed-in user's
  timezone for multi-event reporting, and label the timezone used.
- Keep detailed report metrics and core filters available on web, iOS and
  Android.

## Visual presentation

The report dashboard should pair summary KPI cards with responsive, labeled
visuals:

- Daily sales and revenue over time, with refunds represented distinctly.
- Sales by ticket type and order/payment status.
- Current ticket capacity and sell-through.
- Ticket scans and manual guest check-ins over time, shown as separate series.

Charts must retain readable axis labels, units, legends and text equivalents;
the underlying totals and detail table remain available without relying on
color or chart interaction.

## Existing data and accuracy limits

- `sales.payment_amount` records the sale amount and `sales.status` records its
  current state. Sales have a `created_at` timestamp but no authoritative
  payment timestamp. A date-filtered gross-sales figure therefore needs a
  clearly stated order-date basis unless a reliable payment timestamp is
  introduced. Do not label order creation as payment time.
- Existing refunded sales have no refund amount or refund timestamp. Stripe's
  current `charge.refunded` handler changes the sale status but does not store
  an amount. New refunds must record the actual amount and time; historical
  refunded amounts remain unknown rather than being inferred from the status
  or sale total.
- Manual refunds happen outside Planify. The authorized manual refund flow
  must capture the actual amount and date, and support partial/multiple
  refunds. Stripe refund records must be idempotent.
- `sale_ticket_entries.scanned_at` records ticket scans. `check_ins` records
  manually entered guest check-ins. They are separate records and do not have
  a reliable shared identifier for deduplication.
- Ticket capacities are mutable and sold counts are stored per event date in
  ticket data. Historical capacity snapshots are not available. Capacity
  visuals must be described as current capacity, not historical capacity.
- Event currency is set on the event. Multi-event totals in different
  currencies must be grouped by currency.

## Access and performance

Apply event authorization before computing summaries, chart series, drilldowns
or exports. Event owners and authorized event collaborators can see reports
for their events; global cross-event data requires global permission. Buyer
names, email addresses, transaction references and order details are
restricted to users authorized for the corresponding event. Attendees do not
receive organizer reports.

Use aggregate database queries for totals and chart data, paginate order
details, constrain custom date ranges, and avoid loading all ticket sales or
per-row relationships into memory. Reuse the same report service for web and
mobile so filters, timezone handling, status semantics and currency grouping
remain consistent. Add indexes only where query plans and representative data
show they are needed.

Refund queries normalize the recorded currency (falling back to the event
currency) in a derived table before aggregation. Keep strict SQL mode enabled:
the reporting CI job runs against MySQL and MariaDB with `ONLY_FULL_GROUP_BY`.
