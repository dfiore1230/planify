import Foundation

protocol CheckInRepositoryProtocol {
    func performCheckIn(_ checkIn: CheckIn, instance: InstanceProfile) async throws -> ScanResult
    func fetchCheckIns(eventId: String, instance: InstanceProfile) async throws -> [CheckIn]
    func scanTicket(code: String, eventId: String, gateId: String?, deviceId: String?, instance: InstanceProfile) async throws -> ScanResult
}

final class RemoteCheckInRepository: CheckInRepositoryProtocol {
    private let httpClient: HTTPClientProtocol
    
    init(httpClient: HTTPClientProtocol) {
        self.httpClient = httpClient
    }
    
    func performCheckIn(_ checkIn: CheckIn, instance: InstanceProfile) async throws -> ScanResult {
        struct CheckInRequest: Codable {
            let ticketId: String
            let ticketCode: String?
            let eventId: Int?
            let attendeeName: String?
            let gateId: String?
            let deviceId: String?
            let action: String
            let timestamp: Date
            let idempotencyKey: String
            
            enum CodingKeys: String, CodingKey {
                case ticketId = "ticket_id"
                case ticketCode = "ticket_code"
                case eventId = "event_id"
                case attendeeName = "attendee_name"
                case gateId = "gate_id"
                case deviceId = "device_id"
                case action
                case timestamp = "ts"
                case idempotencyKey = "idempotency_key"
            }
        }
        
        let normalizedEventId = Self.normalizeEventId(checkIn.eventId)

        let request = CheckInRequest(
            ticketId: checkIn.ticketId,
            ticketCode: checkIn.ticketCode,
            eventId: normalizedEventId,
            attendeeName: checkIn.attendeeName ?? "Unknown",
            gateId: checkIn.gateId,
            deviceId: checkIn.deviceId,
            action: checkIn.action.rawValue,
            timestamp: checkIn.timestamp,
            idempotencyKey: checkIn.idempotencyKey()
        )
        
        let result: ScanResult = try await httpClient.request(
            "/api/checkins",
            method: .post,
            query: nil,
            body: request,
            instance: instance,
            additionalHeaders: nil
        )
        return result
    }
    
    func fetchCheckIns(eventId: String, instance: InstanceProfile) async throws -> [CheckIn] {
        struct Response: Decodable { let data: [CheckIn] }
        // Try direct array first using the client's decoding; if that fails upstream it will throw.
        // We'll attempt the wrapped variant by asking for Response and returning its data.
        if let direct: [CheckIn] = try? await httpClient.request(
            "/api/checkins",
            method: .get,
            query: ["event_id": eventId],
            body: Optional<CheckIn>.none,
            instance: instance,
            additionalHeaders: nil
        ) {
            return direct
        }
        let wrapped: Response = try await httpClient.request(
            "/api/checkins",
            method: .get,
            query: ["event_id": eventId],
            body: Optional<CheckIn>.none,
            instance: instance,
            additionalHeaders: nil
        )
        return wrapped.data
    }
    
    func scanTicket(code: String, eventId: String, gateId: String?, deviceId: String?, instance: InstanceProfile) async throws -> ScanResult {
        // Parse QR code - can be either:
        // 1. Plain ticket code: "wk8wfyzjrbrdv5rxvjxjzpx9ggum6uxl"
        // 2. Legacy URL format: "https://domain.com/ticket/view/{event_id}/{ticket_code}"
        
        var ticketCode: String = code.trimmingCharacters(in: .whitespacesAndNewlines)
        
        // Try parsing as URL first (legacy format)
        if let url = URL(string: code) {
            let pathComponents = url.pathComponents.filter { $0 != "/" }
            if pathComponents.count >= 4 && pathComponents[0] == "ticket" && pathComponents[1] == "view" {
                // Legacy URL format: extract ticket code from path
                var extracted = pathComponents[3]
                if let decoded = extracted.removingPercentEncoding { extracted = decoded }
                ticketCode = extracted
                // Extract event_id from path if needed (not used currently)
            }
        }
        // Otherwise, treat the whole code as the ticket code (new format)
        
        struct ScanResponse: Codable {
            let data: ScanData
        }

        struct ScanData: Codable {
            let sale_id: Int
            let entry_id: Int
            let scanned_at: String
            let sale: SaleDetails
        }

        struct SaleDetails: Codable {
            let id: Int
            let status: String
            let name: String
            let email: String
            let event_id: Int
            let event: EventDetails?
            let tickets: [TicketDetails]
        }

        struct EventDetails: Codable {
            let id: String
            let url: String?
            let slug: String?
            let name: String
            let description: String?
            let description_html: String?
            let starts_at: String?
            let duration: Int?
            let timezone: String?
            let venue_id: String?
            let venue: VenueDetails?
            let tickets_enabled: Bool?
            let ticket_currency_code: String?
            let total_tickets_mode: String?
            let ticket_notes: String?
            let ticket_notes_html: String?
            let registration_url: String?
            let event_url: String?
            let payment_method: String?
            let payment_instructions: String?
            let payment_instructions_html: String?
            let flyer_image_id: String?
            let flyer_image_url: String?
            let category: CategoryDetails?
            let has_password: Bool?
            let members: [String]?
            let tickets: [EventTicketDetails]?
            let schedules: [ScheduleDetails]?
            let curator_role: String?
        }

        struct VenueDetails: Codable {
            let id: String
            let url: String?
            let type: String?
            let subdomain: String?
            let name: String?
            let email: String?
            let website: String?
            let description: String?
            let timezone: String?
            let language_code: String?
            let country_code: String?
            let plan_type: String?
            let plan_expires: String?
            let contacts: [String]?
            let import_config: ImportConfigDetails?
            let accept_requests: Bool?
            let request_terms: String?
            let youtube_links: [String]?
            let groups: [String]?
            let address1: String?
            let address2: String?
            let city: String?
            let state: String?
            let postal_code: String?
            let rooms: [RoomDetails]?
        }

        struct ImportConfigDetails: Codable {
            let urls: [String]?
            let cities: [String]?
        }

        struct RoomDetails: Codable {
            let id: String?
            let name: String?
            let details: String?
        }

        struct CategoryDetails: Codable {
            let id: Int?
            let name: String?
        }

        struct EventTicketDetails: Codable {
            let id: String?
            let type: String?
            let price: String?
            let quantity: Int?
            let sold: [String: Int]?
            let description: String?
        }

        struct ScheduleDetails: Codable {
            let id: String?
            let name: String?
            let type: String?
            let subdomain: String?
            let pivot: PivotDetails?
        }

        struct PivotDetails: Codable {
            let group_id: String?
            let is_accepted: Int?
        }

        struct TicketDetails: Codable {
            let id: Int
            let ticket_id: Int
            let quantity: Int
            let usage_status: String
        }
        
        // Ticket secrets must not be placed in search queries or diagnostic logs.
        var resolvedSaleTicketId: Int? = nil
        
        do {
            #if DEBUG
            if ProcessInfo.processInfo.arguments.contains("--uitesting") {
                if ticketCode.starts(with: "UITEST_404") {
                    throw APIError.serverError(statusCode: 404, message: "Ticket not found")
                }
                if ticketCode.starts(with: "UITEST_401") {
                    throw APIError.unauthorized
                }
                if ticketCode.starts(with: "UITEST_2XX_MALFORMED") {
                    return ScanResult(status: .unknown, message: "Unable to confirm scan. Check admission before retrying.")
                }
            }
            #endif

            // Use the proper API endpoint: POST /api/tickets/scan
            // This endpoint requires API key authentication (no CSRF tokens needed)
            struct ScanRequest: Encodable {
                let code: String
                let eventId: String?
            }

            let selectedEventId = eventId.trimmingCharacters(in: .whitespacesAndNewlines)
            let scanRequest = ScanRequest(code: ticketCode, eventId: selectedEventId.isEmpty ? nil : selectedEventId)

            // Use raw request so we can handle unexpected shapes while still
            // honoring a successful 2xx response.
            let (rawData, rawResponse) = try await httpClient.requestRaw(
                "/api/tickets/scan",
                method: .post,
                query: nil,
                body: scanRequest,
                instance: instance,
                additionalHeaders: nil
            )

            // If server returned 2xx, attempt to decode permissively; if decoding
            // fails, attempt JSONSerialization-based extraction as a fallback.
            // A 2xx is never admitted unless the response contains an entry and sale identity.
            if (200..<300).contains(rawResponse.statusCode) {
                // Try structured decode first
                let localDecoder = JSONDecoder()
                localDecoder.keyDecodingStrategy = .convertFromSnakeCase
                localDecoder.dateDecodingStrategy = .iso8601
                if let scanResponse = try? localDecoder.decode(ScanResponse.self, from: rawData) {
                    let data = scanResponse.data
                    let ticketIdStr = String(data.sale_id)
                    let holderName = data.sale.name
                    let eventIdStr = String(data.sale.event_id)
                    let eventName = data.sale.event?.name
                    let checkedInAtDate = ISO8601DateFormatter().date(from: data.scanned_at)
                    let messageStr = "✓ \(holderName) - Ticket scanned successfully"
                    return ScanResult(
                        status: .admitted,
                        ticketId: ticketIdStr,
                        holder: holderName,
                        eventId: eventIdStr,
                        eventName: eventName,
                        checkedInAt: checkedInAtDate,
                        gateId: gateId,
                        serverTime: Date(),
                        message: messageStr,
                        saleTicketId: resolvedSaleTicketId
                    )
                }

                // Fallback: parse with JSONSerialization to extract minimal fields
                if let json = try? JSONSerialization.jsonObject(with: rawData, options: []) as? [String: Any],
                   let dataDict = json["data"] as? [String: Any],
                   let entryId = dataDict["entry_id"] as? Int, entryId > 0,
                   let confirmedSaleId = dataDict["sale_id"] as? Int, confirmedSaleId > 0,
                   let sale = dataDict["sale"] as? [String: Any]
                {
                    let holderName = sale["name"] as? String
                    let saleId = confirmedSaleId
                    let scannedAt = dataDict["scanned_at"] as? String
                    let eventDict = sale["event"] as? [String: Any]
                    let eventName = eventDict?["name"] as? String
                    let eventIdStr = (sale["event_id"] as? Int).map { String($0) } ?? (eventDict?["id"] as? String)

                    let checkedInAtDate = scannedAt.flatMap { ISO8601DateFormatter().date(from: $0) }
                    let messageStr = holderName.map { "✓ \($0) - Ticket scanned successfully" } ?? "✓ Ticket scanned successfully"

                    return ScanResult(
                        status: .admitted,
                        ticketId: String(saleId),
                        holder: holderName,
                        eventId: eventIdStr,
                        eventName: eventName,
                        checkedInAt: checkedInAtDate,
                        gateId: gateId,
                        serverTime: Date(),
                        message: messageStr,
                        saleTicketId: resolvedSaleTicketId
                    )
                }

                // A 2xx without the expected admission identifiers is inconclusive.
                return ScanResult(status: .unknown, message: "Unable to confirm scan. Check admission before retrying.", saleTicketId: resolvedSaleTicketId)
            }

            // If we somehow received a non-2xx response without an error, surface it as a server error
            throw APIError.serverError(statusCode: rawResponse.statusCode, message: String(data: rawData, encoding: .utf8))
        } catch let apiError as APIError {
            // Map common errors to user-friendly scan results
            switch apiError {
            case .serverError(let status, let message):
                let text = message ?? "Ticket scan failed"

                if let data = message?.data(using: .utf8),
                   let response = try? JSONDecoder().decode(ScanErrorResponse.self, from: data) {
                    if status == 409 && response.code == "wrong_event" {
                        return ScanResult(status: .wrongEvent, message: "This ticket is for a different event", saleTicketId: resolvedSaleTicketId)
                    }
                    if status == 409 && response.code == "already_used" {
                        return ScanResult(status: .alreadyUsed, message: "This ticket has already been used", saleTicketId: resolvedSaleTicketId)
                    }
                    if status == 422 && response.code == "individual_ticket_required" {
                        return ScanResult(status: .invalid, message: "Scan an individual ticket QR code", saleTicketId: resolvedSaleTicketId)
                    }
                }

                // 404: Ticket not found
                if status == 404 || text.localizedCaseInsensitiveContains("Ticket not found") {
                    return ScanResult(status: .invalid, message: "Ticket not found", saleTicketId: resolvedSaleTicketId)
                }
                
                // 403: Not authorized
                if status == 403 {
                    return ScanResult(status: .invalid, message: "You are not authorized to scan this ticket", saleTicketId: resolvedSaleTicketId)
                }
                
                // 400: Validation errors (date, payment status)
                if status == 400 {
                    if text.localizedCaseInsensitiveContains("not valid for today") {
                        return ScanResult(status: .wrongDate, message: "This ticket is not valid for today", saleTicketId: resolvedSaleTicketId)
                    }
                    if text.localizedCaseInsensitiveContains("not paid") {
                        return ScanResult(status: .unpaid, message: "This ticket is not paid", saleTicketId: resolvedSaleTicketId)
                    }
                    if text.localizedCaseInsensitiveContains("cancelled") {
                        return ScanResult(status: .cancelled, message: "This ticket is cancelled", saleTicketId: resolvedSaleTicketId)
                    }
                    if text.localizedCaseInsensitiveContains("refunded") {
                        return ScanResult(status: .refunded, message: "This ticket is refunded", saleTicketId: resolvedSaleTicketId)
                    }
                            // Other 400 validation errors
                    return ScanResult(status: .invalid, message: text, saleTicketId: resolvedSaleTicketId)
                }
                
                return ScanResult(status: .unknown, message: text, saleTicketId: resolvedSaleTicketId)
            case .unauthorized:
                return ScanResult(status: .invalid, message: "Unauthorized. Check API key.", saleTicketId: resolvedSaleTicketId)
            case .forbidden:
                return ScanResult(status: .invalid, message: "Forbidden. Missing permissions.", saleTicketId: resolvedSaleTicketId)
            case .decodingError:
                DebugLogger.error("Scan failed due to decoding error")
                return ScanResult(status: .invalid, message: "Invalid server response", saleTicketId: resolvedSaleTicketId)
            default:
                return ScanResult(status: .unknown, message: apiError.errorDescription, saleTicketId: resolvedSaleTicketId)
            }
        }
    }

    private struct ScanErrorResponse: Decodable {
        let code: String?
    }

    private static func normalizeEventId(_ raw: String) -> Int? {
        // Backend expects an integer. Try direct Int, then base64-decoded Int.
        if let direct = Int(raw) { return direct }
        if let decoded = Data(base64Encoded: raw), let decodedString = String(data: decoded, encoding: .utf8), let decodedInt = Int(decodedString) {
            return decodedInt
        }
        return nil
    }
}

