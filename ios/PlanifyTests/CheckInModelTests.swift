#if canImport(XCTest)
import Foundation
import XCTest
import Darwin

@testable import Planify

final class CheckInModelTests: XCTestCase {
    private final class ScanURLProtocol: URLProtocol {
        static var handler: ((URLRequest) throws -> (Int, Data, String))?

        override class func canInit(with request: URLRequest) -> Bool { true }
        override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }

        override func startLoading() {
            guard let client else { return }
            do {
                guard let handler = Self.handler else {
                    throw URLError(.badServerResponse)
                }
                let (status, data, contentType) = try handler(request)
                let response = HTTPURLResponse(
                    url: request.url!,
                    statusCode: status,
                    httpVersion: "HTTP/1.1",
                    headerFields: ["Content-Type": contentType]
                )!
                client.urlProtocol(self, didReceive: response, cacheStoragePolicy: .notAllowed)
                client.urlProtocol(self, didLoad: data)
                client.urlProtocolDidFinishLoading(self)
            } catch {
                client.urlProtocol(self, didFailWithError: error)
            }
        }

        override func stopLoading() {}
    }

    private func requestBody(_ request: URLRequest) throws -> Data {
        if let body = request.httpBody {
            return body
        }
        let stream = try XCTUnwrap(request.httpBodyStream)
        stream.open()
        defer { stream.close() }
        var data = Data()
        var buffer = [UInt8](repeating: 0, count: 1024)
        while stream.hasBytesAvailable {
            let count = stream.read(&buffer, maxLength: buffer.count)
            if count < 0 {
                throw stream.streamError ?? URLError(.cannotDecodeContentData)
            }
            if count == 0 { break }
            data.append(contentsOf: buffer.prefix(count))
        }
        return data
    }

    private func captureDiagnostics(_ operation: () async throws -> Void) async throws -> String {
        let logURL = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString)
        guard FileManager.default.createFile(atPath: logURL.path, contents: nil) else {
            throw CocoaError(.fileWriteUnknown)
        }
        defer { try? FileManager.default.removeItem(at: logURL) }
        let logFile = try FileHandle(forWritingTo: logURL)
        defer { try? logFile.close() }
        let originalStderr = dup(STDERR_FILENO)
        guard originalStderr >= 0 else { throw POSIXError(.EBADF) }
        defer {
            dup2(originalStderr, STDERR_FILENO)
            close(originalStderr)
        }
        fflush(stderr)
        guard dup2(logFile.fileDescriptor, STDERR_FILENO) >= 0 else {
            throw POSIXError(.EBADF)
        }
        try await operation()
        fflush(stderr)
        dup2(originalStderr, STDERR_FILENO)
        try logFile.synchronize()
        return String(decoding: try Data(contentsOf: logURL), as: UTF8.self)
    }

    @MainActor func testEventPermissionsDecodeAndDriveActions() async throws {
        let json = Data(#"""
        {"id":"encoded","name":"Role event","starts_at":"2026-12-10 12:00:00","duration":2,"owner_id":"owner","permissions":{"can_edit":true,"can_clone":true,"can_delete":false,"can_transfer_owner":true,"can_scan":true}}
        """#.utf8)
        for strategy in [JSONDecoder.KeyDecodingStrategy.useDefaultKeys, .convertFromSnakeCase] {
            let decoder = JSONDecoder()
            decoder.dateDecodingStrategy = .iso8601
            decoder.keyDecodingStrategy = strategy
            let event = try decoder.decode(Event.self, from: json)
            XCTAssertEqual(event.ownerId, "owner")
            XCTAssertTrue(event.canEdit)
            XCTAssertTrue(event.canClone)
            XCTAssertFalse(event.canDelete)
            XCTAssertTrue(event.canTransferOwner)
            XCTAssertTrue(event.canScan)
        }
    }

    @MainActor func testScanSendsApiCodeForPlainAndLegacyTicketCodes() async throws {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ScanURLProtocol.self]
        let client = HTTPClient(urlSession: URLSession(configuration: configuration))
        let repository = RemoteCheckInRepository(httpClient: client)
        let instance = InstanceProfile(
            id: UUID(),
            displayName: "Test",
            baseURL: URL(string: "https://example.test/api")!,
            environment: .dev,
            authMethod: .sanctum,
            authEndpoints: nil,
            featureFlags: [:],
            minAppVersion: nil,
            rateLimits: nil,
            tokenIdentifier: nil,
            theme: nil
        )

        let inputs = [
            ("  ticket-123  ", "Mzg5Mjc5"),
            ("https://example.test/ticket/view/1/ticket-123", "Mzg5Mjc5"),
            ("ticket-123", ""),
        ]
        for (input, eventId) in inputs {
            ScanURLProtocol.handler = { request in
                if request.url?.path == "/api/tickets" {
                    return (200, Data(#"{"data":[]}"#.utf8), "application/json")
                }

                XCTAssertEqual(request.url?.path, "/api/tickets/scan")
                XCTAssertEqual(request.httpMethod, "POST")
                let body = try self.requestBody(request)
                let json = try XCTUnwrap(JSONSerialization.jsonObject(with: body) as? [String: String])
                var expected = ["code": "ticket-123"]
                if !eventId.isEmpty { expected["event_id"] = eventId }
                XCTAssertEqual(json, expected)
                return (201, Data(#"{"data":{"sale_id":1,"entry_id":2,"sale":{"id":1,"name":"Guest","event_id":1}}}"#.utf8), "application/json")
            }

            let result = try await repository.scanTicket(
                code: input, eventId: eventId, gateId: nil, deviceId: nil, instance: instance
            )
            XCTAssertEqual(result.status, .admitted)
        }
        ScanURLProtocol.handler = nil
    }

    @MainActor func testScanReportsWrongEventWithoutAdmittingTicket() async throws {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ScanURLProtocol.self]
        let client = HTTPClient(urlSession: URLSession(configuration: configuration))
        let repository = RemoteCheckInRepository(httpClient: client)
        let instance = InstanceProfile(
            id: UUID(), displayName: "Test", baseURL: URL(string: "https://example.test/api")!,
            environment: .dev, authMethod: .sanctum, authEndpoints: nil, featureFlags: [:],
            minAppVersion: nil, rateLimits: nil, tokenIdentifier: nil, theme: nil
        )
        defer { ScanURLProtocol.handler = nil }
        ScanURLProtocol.handler = { request in
            if request.url?.path == "/api/tickets" {
                return (200, Data(#"{"data":[]}"#.utf8), "application/json")
            }
            return (409, Data(#"{"code":"wrong_event","error":"This ticket is for a different event"}"#.utf8), "application/json")
        }

        let result = try await repository.scanTicket(
            code: "ticket-123", eventId: "Mzg5Mjc5", gateId: nil, deviceId: nil, instance: instance
        )
        XCTAssertEqual(result.status, .wrongEvent)
        XCTAssertFalse(result.status.isSuccess)
    }

    @MainActor func testScanReportsAuthenticationAndPermissionErrors() async throws {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ScanURLProtocol.self]
        let client = HTTPClient(urlSession: URLSession(configuration: configuration))
        let repository = RemoteCheckInRepository(httpClient: client)
        let instance = InstanceProfile(
            id: UUID(), displayName: "Test", baseURL: URL(string: "https://example.test/api")!,
            environment: .dev, authMethod: .sanctum, authEndpoints: nil, featureFlags: [:],
            minAppVersion: nil, rateLimits: nil, tokenIdentifier: nil, theme: nil
        )
        defer { ScanURLProtocol.handler = nil }
        for (status, message) in [(401, "Unauthorized. Check API key."), (403, "Forbidden. Missing permissions.")] {
            ScanURLProtocol.handler = { _ in
                (status, Data("{}".utf8), "application/json")
            }
            let result = try await repository.scanTicket(
                code: "ticket-123", eventId: "", gateId: nil, deviceId: nil, instance: instance
            )
            XCTAssertFalse(result.status.isSuccess)
            XCTAssertEqual(result.message, message)
        }
    }

    @MainActor func testMalformedSuccessDoesNotAdmit() async throws {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ScanURLProtocol.self]
        let client = HTTPClient(urlSession: URLSession(configuration: configuration))
        let repository = RemoteCheckInRepository(httpClient: client)
        let instance = InstanceProfile(
            id: UUID(), displayName: "Test", baseURL: URL(string: "https://example.test/api")!,
            environment: .dev, authMethod: .sanctum, authEndpoints: nil, featureFlags: [:],
            minAppVersion: nil, rateLimits: nil, tokenIdentifier: nil, theme: nil
        )
        defer { ScanURLProtocol.handler = nil }
        for body in [
            #"{"unexpected":"ticket-confirmation-secret"}"#,
            #"{"data":{"sale":{"id":1,"name":"Guest","event_id":1}}}"#,
            #"{"data":{"sale_id":1,"sale":{"id":1}}}"#,
        ] {
            ScanURLProtocol.handler = { _ in
                (200, Data(body.utf8), "application/json")
            }
            let result = try await repository.scanTicket(
                code: "ticket-confirmation-secret", eventId: "Mzg5Mjc5", gateId: nil, deviceId: nil, instance: instance
            )
            XCTAssertEqual(result.status, .unknown)
            XCTAssertFalse(result.status.isSuccess)
        }
    }

    @MainActor func testScanReportsDuplicateAndOrderCodesWithoutAdmitting() async throws {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ScanURLProtocol.self]
        let client = HTTPClient(urlSession: URLSession(configuration: configuration))
        let repository = RemoteCheckInRepository(httpClient: client)
        let instance = InstanceProfile(
            id: UUID(), displayName: "Test", baseURL: URL(string: "https://example.test/api")!,
            environment: .dev, authMethod: .sanctum, authEndpoints: nil, featureFlags: [:],
            minAppVersion: nil, rateLimits: nil, tokenIdentifier: nil, theme: nil
        )
        defer { ScanURLProtocol.handler = nil }
        let responses: [(Int, String, ScanResult.Status)] = [
            (409, "already_used", .alreadyUsed),
            (422, "individual_ticket_required", .invalid),
        ]
        for (status, code, expected) in responses {
            ScanURLProtocol.handler = { request in
                if request.url?.path == "/api/tickets" {
                    return (200, Data(#"{"data":[]}"#.utf8), "application/json")
                }
                return (status, Data(#"{"code":"\#(code)","error":"Rejected"}"#.utf8), "application/json")
            }
            let result = try await repository.scanTicket(
                code: "ticket-123", eventId: "Mzg5Mjc5", gateId: nil, deviceId: nil, instance: instance
            )
            XCTAssertEqual(result.status, expected)
            XCTAssertFalse(result.status.isSuccess)
        }
    }

    func testHttpDiagnosticsDoNotLogSecrets() async throws {
        struct Payload: Codable { let code: String }
        struct Expected: Decodable { let ok: Bool }

        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ScanURLProtocol.self]
        let client = HTTPClient(urlSession: URLSession(configuration: configuration))
        let instance = InstanceProfile(
            id: UUID(), displayName: "Test", baseURL: URL(string: "https://example.test/api")!,
            environment: .dev, authMethod: .sanctum, authEndpoints: nil, featureFlags: [:],
            minAppVersion: nil, rateLimits: nil, tokenIdentifier: nil, theme: nil
        )
        APIKeyStore.shared.save(apiKey: "test-api-secret", for: instance)
        defer {
            APIKeyStore.shared.clear(for: instance)
            ScanURLProtocol.handler = nil
        }

        let logs = try await captureDiagnostics {
            ScanURLProtocol.handler = { request in
                XCTAssertEqual(request.value(forHTTPHeaderField: "X-API-Key"), "test-api-secret")
                XCTAssertEqual(request.value(forHTTPHeaderField: "Authorization"), "test-header-secret")
                XCTAssertTrue(request.url?.absoluteString.contains("test-query-secret") == true)
                let body = try self.requestBody(request)
                let json = try XCTUnwrap(JSONSerialization.jsonObject(with: body) as? [String: String])
                XCTAssertEqual(json["code"], "test-body-secret")
                return (200, Data(#"{"unexpected":"test-response-secret"}"#.utf8), "application/json")
            }
            do {
                let _: Expected = try await client.request(
                    "/api/tickets/test-path-secret", method: .post,
                    query: ["query": "test-query-secret"], body: Payload(code: "test-body-secret"),
                    instance: instance, additionalHeaders: ["Authorization": "test-header-secret"]
                )
                XCTFail("Expected a decoding error")
            } catch let APIError.decodingError(_, bodyPreview) {
                XCTAssertNil(bodyPreview)
            }

            ScanURLProtocol.handler = { _ in
                (200, Data("test-response-secret".utf8), "text/html")
            }
            do {
                let _: Expected = try await client.request(
                    "/api/tickets/test-path-secret", method: .get, query: nil,
                    body: Optional<String>.none, instance: instance
                )
                XCTFail("Expected a non-JSON response error")
            } catch let APIError.decodingError(_, bodyPreview) {
                XCTAssertNil(bodyPreview)
            }

            ScanURLProtocol.handler = { _ in
                (400, Data(#"{"error":"test-response-secret"}"#.utf8), "application/json")
            }
            do {
                _ = try await client.requestRaw(
                    "/api/tickets/test-path-secret", method: .post,
                    query: ["query": "test-query-secret"], body: Payload(code: "test-body-secret"),
                    instance: instance, additionalHeaders: ["Authorization": "test-header-secret"]
                )
                XCTFail("Expected a server error")
            } catch let APIError.serverError(statusCode, _) {
                XCTAssertEqual(statusCode, 400)
            }
        }
        XCTAssertTrue(logs.contains("HTTP response status="))
        for secret in ["test-api-secret", "test-path-secret", "test-query-secret",
                       "test-body-secret", "test-header-secret", "test-response-secret"] {
            XCTAssertFalse(logs.contains(secret))
        }
    }

    @MainActor func testEventUpdateDoesNotLogPasswordUrlOrServerError() async throws {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ScanURLProtocol.self]
        let client = HTTPClient(urlSession: URLSession(configuration: configuration))
        let repository = RemoteEventRepository(httpClient: client)
        let instance = InstanceProfile(
            id: UUID(), displayName: "Test", baseURL: URL(string: "https://example.test/api")!,
            environment: .dev, authMethod: .sanctum, authEndpoints: nil, featureFlags: [:],
            minAppVersion: nil, rateLimits: nil, tokenIdentifier: nil, theme: nil
        )
        let event = Event(
            id: "1", name: "Test event", startAt: Date(timeIntervalSince1970: 1_700_000_000),
            endAt: Date(timeIntervalSince1970: 1_700_003_600), venueId: nil,
            onlineURL: URL(string: "https://example.test/test-url-secret")
        )
        let options = RemoteEventRepository.ExtendedEventOptions(eventPassword: "test-password-secret")
        defer { ScanURLProtocol.handler = nil }
        var requestBodies: [[String: Any]] = []

        let logs = try await captureDiagnostics {
            var shouldFail = true
            ScanURLProtocol.handler = { request in
                if request.url?.path == "/api/events/resources" {
                    return (200, Data(#"{"data":{"venues":[]}}"#.utf8), "application/json")
                }
                guard request.httpMethod == "PATCH",
                      let json = try JSONSerialization.jsonObject(with: self.requestBody(request)) as? [String: Any] else {
                    throw URLError(.badServerResponse)
                }
                requestBodies.append(json)
                if shouldFail {
                    return (400, Data(#"{"error":"test-server-secret"}"#.utf8), "application/json")
                }
                return (200, Data(#"{"data":{"id":"1","name":"Test event","starts_at":"2023-11-14T22:13:20Z","url":"https://example.test/test-url-secret"}}"#.utf8), "application/json")
            }

            do {
                _ = try await repository.updateEvent(event, instance: instance, options: options)
                XCTFail("Expected a server error")
            } catch let APIError.serverError(statusCode, message) {
                XCTAssertEqual(statusCode, 400)
                XCTAssertTrue(message?.contains("test-server-secret") == true)
            }

            shouldFail = false
            let updated = try await repository.updateEvent(event, instance: instance, options: options)
            XCTAssertEqual(updated.id, event.id)
        }
        XCTAssertEqual(requestBodies.count, 2)
        for body in requestBodies {
            XCTAssertEqual(body["event_password"] as? String, "test-password-secret")
            XCTAssertEqual(body["event_url"] as? String, "https://example.test/test-url-secret")
        }
        XCTAssertTrue(logs.contains("event_update_failure"))
        XCTAssertTrue(logs.contains("event_update_success"))
        for secret in ["test-password-secret", "test-url-secret", "test-server-secret"] {
            XCTAssertFalse(logs.contains(secret))
        }
    }

    func testCheckInCreation() {
        let checkIn = CheckIn(
            ticketId: "T123",
            ticketCode: "ABC-123",
            eventId: "E1",
            gateId: "Gate-A",
            deviceId: "Device-1",
            action: .checkIn
        )
        
        XCTAssertEqual(checkIn.ticketId, "T123")
        XCTAssertEqual(checkIn.ticketCode, "ABC-123")
        XCTAssertEqual(checkIn.eventId, "E1")
        XCTAssertEqual(checkIn.gateId, "Gate-A")
        XCTAssertEqual(checkIn.deviceId, "Device-1")
        XCTAssertEqual(checkIn.action, .checkIn)
        XCTAssertFalse(checkIn.isOffline)
        XCTAssertNil(checkIn.syncedAt)
    }
    
    func testIdempotencyKey() {
        let timestamp = Date(timeIntervalSince1970: 1000000)
        let checkIn = CheckIn(
            ticketId: "T123",
            eventId: "E1",
            deviceId: "Device-1",
            action: .checkIn,
            timestamp: timestamp
        )
        
        let key = checkIn.idempotencyKey()
        XCTAssertTrue(key.contains("Device-1"))
        XCTAssertTrue(key.contains("T123"))
        XCTAssertTrue(key.contains("1000000"))
    }
    
    func testCheckInDecoding() throws {
        let json = """
        {
            "id": "C123",
            "ticket_id": "T456",
            "ticket_code": "XYZ-789",
            "event_id": "E1",
            "gate_id": "Gate-B",
            "device_id": "Device-2",
            "action": "checkin",
            "timestamp": "2025-01-01T12:00:00Z",
            "is_offline": false
        }
        """
        
        let data = json.data(using: .utf8)!
        let decoder = JSONDecoder()
        decoder.dateDecodingStrategy = .iso8601
        let checkIn = try decoder.decode(CheckIn.self, from: data)
        
        XCTAssertEqual(checkIn.id, "C123")
        XCTAssertEqual(checkIn.ticketId, "T456")
        XCTAssertEqual(checkIn.ticketCode, "XYZ-789")
        XCTAssertEqual(checkIn.eventId, "E1")
        XCTAssertEqual(checkIn.gateId, "Gate-B")
        XCTAssertEqual(checkIn.deviceId, "Device-2")
        XCTAssertEqual(checkIn.action, .checkIn)
        XCTAssertFalse(checkIn.isOffline)
    }
    
    func testScanResultDecoding() throws {
        let json = """
        {
            "status": "admitted",
            "ticket_id": "T123",
            "holder_name": "John Doe",
            "event_id": "E1",
            "event_name": "Concert",
            "checked_in_at": "2025-01-01T19:00:00Z",
            "gate_id": "Gate-A",
            "server_time": "2025-01-01T19:00:01Z",
            "message": "Welcome!"
        }
        """
        
        let data = json.data(using: .utf8)!
        let decoder = JSONDecoder()
        decoder.dateDecodingStrategy = .iso8601
        let result = try decoder.decode(ScanResult.self, from: data)
        
        XCTAssertEqual(result.status, .admitted)
        XCTAssertEqual(result.ticketId, "T123")
        XCTAssertEqual(result.holder, "John Doe")
        XCTAssertEqual(result.eventId, "E1")
        XCTAssertEqual(result.eventName, "Concert")
        XCTAssertEqual(result.gateId, "Gate-A")
        XCTAssertEqual(result.message, "Welcome!")
        XCTAssertTrue(result.status.isSuccess)
    }
    
    func testScanResultStatuses() {
        let admitted = ScanResult(status: .admitted)
        XCTAssertTrue(admitted.status.isSuccess)
        XCTAssertEqual(admitted.status.displayName, "Admitted")
        
        let alreadyUsed = ScanResult(status: .alreadyUsed)
        XCTAssertFalse(alreadyUsed.status.isSuccess)
        XCTAssertEqual(alreadyUsed.status.displayName, "Already Used")
        
        let refunded = ScanResult(status: .refunded)
        XCTAssertFalse(refunded.status.isSuccess)
        XCTAssertEqual(refunded.status.displayName, "Refunded")
        
        let wrongEvent = ScanResult(status: .wrongEvent)
        XCTAssertFalse(wrongEvent.status.isSuccess)
        XCTAssertEqual(wrongEvent.status.displayName, "Wrong Event")
    }
    
    func testCheckInEncoding() throws {
        let checkIn = CheckIn(
            id: "C1",
            ticketId: "T1",
            ticketCode: "CODE-1",
            eventId: "E1",
            gateId: "Gate-A",
            deviceId: "Device-1",
            action: .checkIn,
            timestamp: Date(timeIntervalSince1970: 1000000),
            isOffline: true
        )
        
        let encoder = JSONEncoder()
        encoder.dateEncodingStrategy = .iso8601
        let data = try encoder.encode(checkIn)
        
        // Decode it back to verify
        let decoder = JSONDecoder()
        decoder.dateDecodingStrategy = .iso8601
        let decoded = try decoder.decode(CheckIn.self, from: data)
        
        XCTAssertEqual(decoded.id, checkIn.id)
        XCTAssertEqual(decoded.ticketId, checkIn.ticketId)
        XCTAssertEqual(decoded.action, checkIn.action)
        XCTAssertEqual(decoded.isOffline, checkIn.isOffline)
    }
}
#endif
