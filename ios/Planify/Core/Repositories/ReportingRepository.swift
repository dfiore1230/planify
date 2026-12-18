import Foundation

struct ReportingData: Decodable {
    let filters: ReportingFilters
    let currencies: [String: CurrencyReport]
    let events: [ReportingEvent]
    let options: ReportingOptions
}

struct ReportingFilters: Decodable {
    let from: String
    let to: String
    let timezone: String
    let period: String
    let ticketType: String?
    let status: String
    let attendanceSource: String
}

struct ReportingOptions: Decodable {
    let ticketTypes: [String]
    let statuses: [String]
    let attendanceSources: [String]
    let periods: [String]
}

struct ReportingEvent: Decodable, Identifiable {
    let id: Int
    let name: String
    let currency: String
}

struct CurrencyReport: Decodable {
    let metrics: ReportMetrics
    let capacity: ReportCapacity
    let daily: [DailyReportPoint]
    let ticketTypes: [TicketTypeReport]
}

struct ReportMetrics: Decodable {
    let grossPaid: Double
    let paidOrders: Int
    let actualRefundsForOrderCohort: Double
    let netAfterKnownRefunds: Double
    let unknownHistoricalRefundOrders: Int
}

struct ReportCapacity: Decodable {
    let capacity: Int?
    let sold: Int
    let sellThroughPercent: Double?
}

struct DailyReportPoint: Decodable, Identifiable {
    let date: String
    let paidOrders: Int
    let grossPaid: Double
    let refunds: Double
    let scans: Int
    let manualCheckIns: Int

    var id: String { date }
}

struct TicketTypeReport: Decodable, Identifiable {
    let type: String
    let status: String
    let orders: Int
    let quantity: Int

    var id: String { "\(type)-\(status)" }
}

struct ReportingOrderPage: Decodable {
    let data: [ReportingOrder]
    let currentPage: Int
    let lastPage: Int
}

struct ReportingOrder: Decodable, Identifiable {
    struct Ticket: Decodable {
        let type: String
        let quantity: Int
    }

    let id: Int
    let event: String?
    let orderDate: String?
    let eventDate: String?
    let buyerName: String?
    let buyerEmail: String?
    let status: String
    let tickets: [Ticket]
    let quantity: Int
    let amount: Double
    let currency: String
    let paymentMethod: String?
    let transactionReference: String?
}

final class RemoteReportingRepository {
    private let httpClient: HTTPClientProtocol

    init(httpClient: HTTPClientProtocol) {
        self.httpClient = httpClient
    }

    func fetch(
        eventId: Int?,
        from: String,
        to: String,
        period: String,
        ticketType: String,
        status: String,
        attendanceSource: String,
        instance: InstanceProfile
    ) async throws -> ReportingData {
        struct Envelope: Decodable {
            let data: ReportingData
        }

        var query: [String: String?] = [
            "from": from,
            "to": to,
            "period": period,
            "ticket_type": ticketType.isEmpty ? nil : ticketType,
            "status": status,
            "attendance_source": attendanceSource
        ]
        if let eventId {
            query["event_id"] = String(eventId)
        }

        let response: Envelope = try await httpClient.request(
            "/api/reports",
            method: .get,
            query: query,
            body: Optional<String>.none,
            instance: instance
        )
        return response.data
    }

    func exportCsv(
        eventId: Int?,
        from: String,
        to: String,
        period: String,
        ticketType: String,
        status: String,
        attendanceSource: String,
        instance: InstanceProfile
    ) async throws -> Data {
        var query: [String: String?] = [
            "from": from,
            "to": to,
            "period": period,
            "ticket_type": ticketType.isEmpty ? nil : ticketType,
            "status": status,
            "attendance_source": attendanceSource
        ]
        if let eventId {
            query["event_id"] = String(eventId)
        }

        let (data, response) = try await httpClient.requestRaw(
            "/api/reports/export/csv",
            method: .get,
            query: query,
            body: Optional<String>.none,
            instance: instance,
            additionalHeaders: ["Accept": "text/csv"]
        )
        guard response.value(forHTTPHeaderField: "Content-Type")?.lowercased().contains("text/csv") == true else {
            throw APIError.decodingError(
                NSError(domain: "ReportingRepository", code: -1, userInfo: [NSLocalizedDescriptionKey: "The server did not return a CSV report."]),
                bodyPreview: nil
            )
        }
        return data
    }

    func fetchOrders(
        eventId: Int?,
        from: String,
        to: String,
        period: String,
        ticketType: String,
        status: String,
        page: Int,
        instance: InstanceProfile
    ) async throws -> ReportingOrderPage {
        struct Envelope: Decodable {
            let data: ReportingOrderPage
        }

        var query: [String: String?] = [
            "from": from,
            "to": to,
            "period": period,
            "ticket_type": ticketType.isEmpty ? nil : ticketType,
            "status": status,
            "page": String(page)
        ]
        if let eventId {
            query["event_id"] = String(eventId)
        }

        let response: Envelope = try await httpClient.request(
            "/api/reports/orders",
            method: .get,
            query: query,
            body: Optional<String>.none,
            instance: instance
        )
        return response.data
    }
}
