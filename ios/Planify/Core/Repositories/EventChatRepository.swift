import Foundation

struct EventChatMessage: Identifiable, Codable, Equatable {
    let id: Int
    let body: String?
    let imageUrl: String?
    let createdAt: String?
    let author: EventChatAuthor
    let canDelete: Bool
}

struct EventChatAuthor: Codable, Equatable {
    let id: String
    let name: String?
}

struct EventChatListResponse: Codable {
    let data: [EventChatMessage]
    let meta: EventChatMeta
}

struct EventChatMeta: Codable {
    let latestId: Int
}

struct EventChatPostRequest: Encodable {
    let body: String?
    let imageUrl: String?
}

struct EventChatReportRequest: Encodable {
    let reason: String?
}

struct EventChatRepository {
    let httpClient: HTTPClientProtocol

    func list(eventId: String, sinceId: Int, instance: InstanceProfile) async throws -> EventChatListResponse {
        try await httpClient.request(
            "/api/events/\(eventId)/chat",
            method: .get,
            query: ["since_id": String(sinceId)],
            body: nil,
            instance: instance
        )
    }

    func post(eventId: String, body: String?, imageUrl: String?, instance: InstanceProfile) async throws {
        let _: EventChatPostResponse = try await httpClient.request(
            "/api/events/\(eventId)/chat",
            method: .post,
            query: nil,
            body: EventChatPostRequest(body: body, imageUrl: imageUrl),
            instance: instance
        )
    }

    func report(eventId: String, messageId: Int, reason: String?, instance: InstanceProfile) async throws {
        let _: EventChatActionResponse = try await httpClient.request(
            "/api/events/\(eventId)/chat/\(messageId)/report",
            method: .post,
            query: nil,
            body: EventChatReportRequest(reason: reason),
            instance: instance
        )
    }

    func delete(eventId: String, messageId: Int, instance: InstanceProfile) async throws {
        try await httpClient.requestVoid(
            "/api/events/\(eventId)/chat/\(messageId)",
            method: .delete,
            query: nil,
            body: nil,
            instance: instance
        )
    }
}

private struct EventChatPostResponse: Decodable {
    let data: EventChatMessage
}

private struct EventChatActionResponse: Decodable {
    let meta: [String: String]?
}
