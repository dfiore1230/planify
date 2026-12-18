import SwiftUI
import UIKit

struct ReportsView: View {
    @EnvironmentObject private var instanceStore: InstanceStore
    @Environment(\.httpClient) private var httpClient
    @Environment(\.theme) private var theme

    @State private var report: ReportingData?
    @State private var selectedEventID = 0
    @State private var fromDate = Calendar.current.date(byAdding: .day, value: -29, to: .now) ?? .now
    @State private var toDate = Date.now
    @State private var selectedPeriod = "last_30_days"
    @State private var selectedTicketType = ""
    @State private var selectedStatus = "all"
    @State private var selectedAttendanceSource = "all"
    @State private var isLoading = false
    @State private var isExporting = false
    @State private var errorMessage: String?
    @State private var exportError: String?
    @State private var exportURL: URL?
    @State private var isSharingExport = false
    @State private var orders: [ReportingOrder] = []
    @State private var orderPage = 0
    @State private var lastOrderPage = 1
    @State private var isLoadingOrders = false
    @State private var orderError: String?

    var body: some View {
        NavigationStack {
            Form {
                Section("Filters") {
                    Picker("Event", selection: $selectedEventID) {
                        Text("All authorized events").tag(0)
                        ForEach(report?.events ?? []) { event in
                            Text(event.name).tag(event.id)
                        }
                    }
                    Picker("Date range", selection: $selectedPeriod) {
                        Text("Today").tag("today")
                        Text("Last 7 days").tag("last_7_days")
                        Text("Last 30 days").tag("last_30_days")
                        Text("Last 90 days").tag("last_90_days")
                        Text("This month").tag("this_month")
                        Text("Last month").tag("last_month")
                        Text("Custom dates").tag("custom")
                    }
                    if selectedPeriod == "custom" {
                        DatePicker("From", selection: $fromDate, displayedComponents: .date)
                            .onChange(of: fromDate) { _ in selectedPeriod = "custom" }
                        DatePicker("To", selection: $toDate, displayedComponents: .date)
                            .onChange(of: toDate) { _ in selectedPeriod = "custom" }
                    } else if let report {
                        Text("Displayed range: \(report.filters.from) to \(report.filters.to)")
                            .font(.footnote)
                            .foregroundStyle(.secondary)
                    }
                    Picker("Ticket type", selection: $selectedTicketType) {
                        Text("All ticket types").tag("")
                        ForEach(report?.options.ticketTypes ?? [], id: \.self) { type in
                            Text(type).tag(type)
                        }
                    }
                    Picker("Order status", selection: $selectedStatus) {
                        Text("All statuses").tag("all")
                        ForEach(report?.options.statuses ?? [], id: \.self) { status in
                            Text(status.capitalized).tag(status)
                        }
                    }
                    Picker("Attendance series", selection: $selectedAttendanceSource) {
                        Text("Scans and manual check-ins").tag("all")
                        Text("Scans only").tag("scans")
                        Text("Manual check-ins only").tag("manual_check_ins")
                    }
                    Button("Apply filters") {
                        Task { await loadReport() }
                    }
                    Button {
                        Task { await exportReport() }
                    } label: {
                        Label(isExporting ? "Preparing CSV…" : "Share filtered orders (CSV)", systemImage: "square.and.arrow.up")
                    }
                    .disabled(isExporting || isLoading || instanceStore.activeInstance == nil)
                    if let exportError {
                        Text(exportError)
                            .foregroundStyle(.red)
                    }
                }

                if isLoading {
                    Section {
                        ProgressView("Loading reports")
                    }
                }

                if let errorMessage {
                    Section("Unable to load reports") {
                        Text(errorMessage)
                            .foregroundStyle(.red)
                        Button("Retry") {
                            Task { await loadReport() }
                        }
                    }
                }

                if let report {
                    Section {
                        Text("Dates use \(report.filters.timezone). Sales are grouped by order date; refunds by refund date.")
                            .font(.footnote)
                            .foregroundStyle(.secondary)
                    }

                    ForEach(report.currencies.keys.sorted(), id: \.self) { currency in
                        if let currencyReport = report.currencies[currency] {
                            currencySection(currency, report: currencyReport)
                        }
                    }
                    if report.currencies.isEmpty {
                        Section {
                            Label("No report data", systemImage: "chart.bar")
                            Text("No sales or attendance activity was found for this period.")
                                .font(.footnote)
                                .foregroundStyle(.secondary)
                        }
                    }

                    Section("Order details") {
                        if orders.isEmpty && !isLoadingOrders {
                            Text("No orders match these filters.")
                                .foregroundStyle(.secondary)
                        }
                        ForEach(orders) { order in
                            VStack(alignment: .leading, spacing: 4) {
                                Text(order.buyerName ?? "Order #\(order.id)")
                                    .font(.headline)
                                if let buyerEmail = order.buyerEmail {
                                    Text(buyerEmail)
                                }
                                Text("\(order.status.capitalized) · \(order.quantity) tickets · \(money(order.amount, currency: order.currency))")
                                Text(order.tickets.map { "\($0.type) × \($0.quantity)" }.joined(separator: ", "))
                                if let eventName = order.event {
                                    Text(eventName)
                                }
                                Text(order.orderDate ?? "Order date unavailable")
                            }
                            .font(.footnote)
                            .padding(.vertical, 4)
                        }
                        if isLoadingOrders {
                            ProgressView("Loading orders")
                        }
                        if let orderError {
                            Text(orderError)
                                .foregroundStyle(.red)
                        }
                        if orderPage < lastOrderPage {
                            Button("Load more orders") {
                                Task { await loadOrders(reset: false) }
                            }
                            .disabled(isLoadingOrders)
                        }
                    }
                }
            }
            .navigationTitle("Reports")
            .task { await loadReport() }
            .sheet(isPresented: $isSharingExport, onDismiss: {
                guard let exportURL else { return }
                do {
                    try FileManager.default.removeItem(at: exportURL)
                } catch {
                    exportError = error.localizedDescription
                }
                self.exportURL = nil
            }) {
                if let exportURL {
                    ActivityViewController(activityItems: [exportURL])
                }
            }
        }
        .tint(theme.accent)
    }

    @ViewBuilder
    private func currencySection(_ currency: String, report: CurrencyReport) -> some View {
        Section("\(currency) report") {
            LabeledContent("Gross paid", value: money(report.metrics.grossPaid, currency: currency))
            LabeledContent("Paid orders", value: report.metrics.paidOrders.formatted())
            LabeledContent("Known refunds", value: money(report.metrics.actualRefundsForOrderCohort, currency: currency))
            LabeledContent("Net after known refunds", value: money(report.metrics.netAfterKnownRefunds, currency: currency))

            if report.metrics.unknownHistoricalRefundOrders > 0 {
                Text("\(report.metrics.unknownHistoricalRefundOrders) historical refunded order(s) have no recorded amount. Net is incomplete.")
                    .font(.footnote)
                    .foregroundStyle(.orange)
            }

            Text("Paid orders per day")
                .font(.headline)
            DailyBarChart(
                points: report.daily,
                value: \.paidOrders,
                accessibilityName: "Paid orders",
                color: .indigo
            )

            Text("Revenue and refunds per day")
                .font(.headline)
            GroupedDailyBarChart(points: report.daily, currency: currency)

            Text("Attendance activity per day")
                .font(.headline)
            AttendanceBarChart(points: report.daily)
            Text("Scans and manual check-ins are separate records and are not combined.")
                .font(.footnote)
                .foregroundStyle(.secondary)

            Text("Orders by ticket type and status")
                .font(.headline)
            ForEach(Dictionary(grouping: report.ticketTypes, by: \.type).keys.sorted(), id: \.self) { type in
                let rows = Dictionary(grouping: report.ticketTypes, by: \.type)[type] ?? []
                let totalOrders = max(rows.reduce(0) { $0 + $1.orders }, 1)
                VStack(alignment: .leading, spacing: 4) {
                    Text(type)
                        .font(.subheadline)
                    GeometryReader { geometry in
                        HStack(spacing: 0) {
                            ForEach(rows) { row in
                                Rectangle()
                                    .fill(statusColor(row.status))
                                    .frame(width: geometry.size.width * CGFloat(row.orders) / CGFloat(totalOrders))
                                    .accessibilityLabel("\(row.status): \(row.orders) orders")
                            }
                        }
                    }
                    .frame(height: 14)
                    Text(rows.map { "\($0.status.capitalized): \($0.orders)" }.joined(separator: " · "))
                        .font(.caption)
                        .foregroundStyle(.secondary)
                }
                .padding(.vertical, 4)
            }
            HStack {
                ForEach(["paid", "unpaid", "cancelled", "expired", "refunded"], id: \.self) { status in
                    Label(status.capitalized, systemImage: "square.fill")
                        .foregroundStyle(statusColor(status))
                }
            }
            .font(.caption)

            if let capacity = report.capacity.capacity {
                Text("Current capacity: \(report.capacity.sold.formatted()) / \(capacity.formatted())")
                ProgressView(value: min(Double(report.capacity.sold), Double(capacity)), total: Double(max(capacity, 1)))
                    .tint(.indigo)
                Text("\(report.capacity.sellThroughPercent ?? 0, specifier: "%.1f")% sell-through (current capacity)")
                    .font(.caption)
                    .foregroundStyle(.secondary)
            } else {
                Text("Current capacity is unlimited or unknown. \(report.capacity.sold.formatted()) tickets sold.")
                    .font(.footnote)
            }

            DisclosureGroup("Daily values") {
                ForEach(report.daily) { point in
                    VStack(alignment: .leading, spacing: 2) {
                        Text(point.date).font(.subheadline)
                        Text("\(point.paidOrders) paid orders · \(money(point.grossPaid, currency: currency)) revenue · \(money(point.refunds, currency: currency)) refunds")
                        Text("\(point.scans) scans · \(point.manualCheckIns) manual check-ins")
                    }
                    .font(.caption)
                    .padding(.vertical, 3)
                }
            }
        }
    }

    @MainActor
    private func loadReport() async {
        guard let instance = instanceStore.activeInstance else { return }
        guard fromDate <= toDate else {
            errorMessage = "The start date must be on or before the end date."
            report = nil
            return
        }

        isLoading = true
        errorMessage = nil
        orders = []
        orderPage = 0
        orderError = nil
        defer { isLoading = false }

        do {
            report = try await RemoteReportingRepository(httpClient: httpClient).fetch(
                eventId: selectedEventID == 0 ? nil : selectedEventID,
                from: dateString(fromDate),
                to: dateString(toDate),
                period: selectedPeriod,
                ticketType: selectedTicketType,
                status: selectedStatus,
                attendanceSource: selectedAttendanceSource,
                instance: instance
            )
            await loadOrders(reset: true)
        } catch {
            errorMessage = error.localizedDescription
        }
    }

    @MainActor
    private func loadOrders(reset: Bool) async {
        guard let instance = instanceStore.activeInstance else { return }
        let requestedPage = reset ? 1 : orderPage + 1
        isLoadingOrders = true
        orderError = nil
        if reset {
            orders = []
            orderPage = 0
        }
        defer { isLoadingOrders = false }

        do {
            let result = try await RemoteReportingRepository(httpClient: httpClient).fetchOrders(
                eventId: selectedEventID == 0 ? nil : selectedEventID,
                from: dateString(fromDate),
                to: dateString(toDate),
                period: selectedPeriod,
                ticketType: selectedTicketType,
                status: selectedStatus,
                page: requestedPage,
                instance: instance
            )
            orders = reset ? result.data : orders + result.data
            orderPage = result.currentPage
            lastOrderPage = result.lastPage
        } catch {
            orderError = error.localizedDescription
        }
    }

    @MainActor
    private func exportReport() async {
        guard let instance = instanceStore.activeInstance else {
            exportError = "Select a server before exporting."
            return
        }

        isExporting = true
        exportError = nil
        defer { isExporting = false }

        do {
            let data = try await RemoteReportingRepository(httpClient: httpClient).exportCsv(
                eventId: selectedEventID == 0 ? nil : selectedEventID,
                from: dateString(fromDate),
                to: dateString(toDate),
                period: selectedPeriod,
                ticketType: selectedTicketType,
                status: selectedStatus,
                attendanceSource: selectedAttendanceSource,
                instance: instance
            )
            let url = FileManager.default.temporaryDirectory
                .appendingPathComponent("planify-report-orders.csv")
            try data.write(to: url, options: .atomic)
            exportURL = url
            isSharingExport = true
        } catch {
            exportError = error.localizedDescription
        }
    }

    private func dateString(_ date: Date) -> String {
        let formatter = DateFormatter()
        formatter.calendar = Calendar(identifier: .gregorian)
        formatter.locale = Locale(identifier: "en_US_POSIX")
        formatter.timeZone = TimeZone.current
        formatter.dateFormat = "yyyy-MM-dd"
        return formatter.string(from: date)
    }

    private func money(_ amount: Double, currency: String) -> String {
        "\(amount.formatted(.number.precision(.fractionLength(2)))) \(currency)"
    }

    private func statusColor(_ status: String) -> Color {
        switch status {
        case "paid": .green
        case "unpaid": .orange
        case "cancelled": .gray
        case "expired": .purple
        case "refunded": .red
        default: .secondary
        }
    }
}

private struct ActivityViewController: UIViewControllerRepresentable {
    let activityItems: [Any]

    func makeUIViewController(context: Context) -> UIActivityViewController {
        let controller = UIActivityViewController(activityItems: activityItems, applicationActivities: nil)
        controller.popoverPresentationController?.sourceView = controller.view
        controller.popoverPresentationController?.sourceRect = CGRect(
            x: controller.view.bounds.midX,
            y: controller.view.bounds.midY,
            width: 0,
            height: 0
        )
        return controller
    }

    func updateUIViewController(_ controller: UIActivityViewController, context: Context) {}
}

private struct DailyBarChart: View {
    let points: [DailyReportPoint]
    let value: KeyPath<DailyReportPoint, Int>
    let accessibilityName: String
    let color: Color

    var body: some View {
        let maximum = max(points.map { $0[keyPath: value] }.max() ?? 0, 1)
        ScrollView(.horizontal) {
            HStack(alignment: .bottom, spacing: 8) {
                ForEach(points) { point in
                    VStack(spacing: 4) {
                        RoundedRectangle(cornerRadius: 3)
                            .fill(color)
                            .frame(width: 14, height: max(2, 84 * CGFloat(point[keyPath: value]) / CGFloat(maximum)))
                        Text(String(point.date.suffix(2)))
                            .font(.system(size: 9))
                            .foregroundStyle(.secondary)
                    }
                    .accessibilityElement(children: .ignore)
                    .accessibilityLabel("\(point.date): \(point[keyPath: value]) \(accessibilityName)")
                }
            }
            .frame(height: 110, alignment: .bottom)
        }
    }
}

private struct GroupedDailyBarChart: View {
    let points: [DailyReportPoint]
    let currency: String

    var body: some View {
        let maximum = max(points.map { max($0.grossPaid, $0.refunds) }.max() ?? 0, 1)
        ScrollView(.horizontal) {
            HStack(alignment: .bottom, spacing: 8) {
                ForEach(points) { point in
                    VStack(spacing: 4) {
                        HStack(alignment: .bottom, spacing: 2) {
                            bar(point.grossPaid, maximum: maximum, color: .green)
                            bar(point.refunds, maximum: maximum, color: .red)
                        }
                        Text(String(point.date.suffix(2)))
                            .font(.system(size: 9))
                            .foregroundStyle(.secondary)
                    }
                    .accessibilityElement(children: .ignore)
                    .accessibilityLabel("\(point.date): revenue \(money(point.grossPaid)), refunds \(money(point.refunds))")
                }
            }
            .frame(height: 110, alignment: .bottom)
        }
        HStack {
            Label("Revenue", systemImage: "square.fill").foregroundStyle(.green)
            Label("Refunds", systemImage: "square.fill").foregroundStyle(.red)
        }
        .font(.caption)
    }

    private func bar(_ amount: Double, maximum: Double, color: Color) -> some View {
        RoundedRectangle(cornerRadius: 3)
            .fill(color)
            .frame(width: 9, height: max(2, 84 * CGFloat(amount) / CGFloat(maximum)))
    }

    private func money(_ amount: Double) -> String {
        "\(amount.formatted(.number.precision(.fractionLength(2)))) \(currency)"
    }
}

private struct AttendanceBarChart: View {
    let points: [DailyReportPoint]

    var body: some View {
        let maximum = max(points.map { max($0.scans, $0.manualCheckIns) }.max() ?? 0, 1)
        ScrollView(.horizontal) {
            HStack(alignment: .bottom, spacing: 8) {
                ForEach(points) { point in
                    VStack(spacing: 4) {
                        HStack(alignment: .bottom, spacing: 2) {
                            bar(point.scans, maximum: maximum, color: .blue)
                            bar(point.manualCheckIns, maximum: maximum, color: .orange)
                        }
                        Text(String(point.date.suffix(2)))
                            .font(.system(size: 9))
                            .foregroundStyle(.secondary)
                    }
                    .accessibilityElement(children: .ignore)
                    .accessibilityLabel("\(point.date): \(point.scans) scans, \(point.manualCheckIns) manual check-ins")
                }
            }
            .frame(height: 110, alignment: .bottom)
        }
        HStack {
            Label("Scans", systemImage: "square.fill").foregroundStyle(.blue)
            Label("Manual check-ins", systemImage: "square.fill").foregroundStyle(.orange)
        }
        .font(.caption)
    }

    private func bar(_ count: Int, maximum: Int, color: Color) -> some View {
        RoundedRectangle(cornerRadius: 3)
            .fill(color)
            .frame(width: 9, height: max(2, 84 * CGFloat(count) / CGFloat(maximum)))
    }
}
