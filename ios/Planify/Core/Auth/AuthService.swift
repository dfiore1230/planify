import Foundation
import Combine
import Security
import CryptoKit
import SwiftUI

// DebugLogger mirrors output to the Xcode console even when stdout/stderr
// are not presented as a TTY (e.g., when running under the debugger).
// Using it here keeps keychain diagnostics visible during debugging sessions.

/// Browser-based account sign-in, with legacy API-key support.
struct AuthService {
    let httpClient: HTTPClientProtocol

    init(httpClient: HTTPClientProtocol) {
        self.httpClient = httpClient
    }

    struct BrowserSignIn: Decodable {
        let id: String
        let authorizationUrl: URL
        let expiresIn: Int
    }

    private struct StartBody: Encodable {
        let challenge: String
        let deviceName = "Planify for iOS"
        let platform = "ios"
    }

    private struct ExchangeBody: Encodable {
        let id: String
        let verifier: String
    }

    private struct TokenResponse: Decodable {
        struct Account: Decodable { let email: String }
        let token: String
        let expiresAt: String
        let user: Account
    }

    func beginSignIn(instance: InstanceProfile) async throws -> (BrowserSignIn, String) {
        guard instance.baseURL.scheme == "https" else {
            throw APIError.serverError(statusCode: 0, message: "Sign-in requires an HTTPS server.")
        }
        var bytes = [UInt8](repeating: 0, count: 32)
        guard SecRandomCopyBytes(kSecRandomDefault, bytes.count, &bytes) == errSecSuccess else {
            throw APIError.unknown
        }
        let verifier = Data(bytes).base64URLEncoded
        let challenge = Data(SHA256.hash(data: Data(verifier.utf8))).base64URLEncoded
        let flow: BrowserSignIn = try await httpClient.request(
            "auth/mobile/start", method: .post, query: nil,
            body: StartBody(challenge: challenge), instance: instance)
        guard flow.authorizationUrl.scheme == "https",
              flow.authorizationUrl.host == instance.baseURL.host,
              flow.authorizationUrl.port == instance.baseURL.port else {
            throw APIError.serverError(statusCode: 0, message: "Server returned an unsafe sign-in URL.")
        }
        return (flow, verifier)
    }

    func finishSignIn(flow: BrowserSignIn, verifier: String, instance: InstanceProfile) async throws {
        let deadline = Date().addingTimeInterval(TimeInterval(min(flow.expiresIn, 600)))
        while Date() < deadline {
            try Task.checkCancellation()
            let (data, response) = try await httpClient.requestRaw(
                "auth/mobile/exchange", method: .post, query: nil,
                body: ExchangeBody(id: flow.id, verifier: verifier), instance: instance, additionalHeaders: nil)
            if response.statusCode == 202 {
                try await Task.sleep(nanoseconds: 3_000_000_000)
                continue
            }
            let decoder = JSONDecoder()
            decoder.keyDecodingStrategy = .convertFromSnakeCase
            let result = try decoder.decode(TokenResponse.self, from: data)
            guard let expiry = ISO8601DateFormatter().date(from: result.expiresAt),
                  expiry > Date(), result.token.hasPrefix("pm_") else {
                throw APIError.serverError(statusCode: 0, message: "Server returned an invalid session.")
            }
            try await MainActor.run {
                try Task.checkCancellation()
                try AuthTokenStore.shared.saveSecurely(session: AuthSession(
                    token: result.token, expiryDate: expiry, email: result.user.email), for: instance)
                APIKeyStore.shared.clear(for: instance)
            }
            return
        }
        throw APIError.serverError(statusCode: 401, message: "Sign-in expired. Please try again.")
    }

    func signOut(instance: InstanceProfile) async throws {
        do {
            try await httpClient.requestVoid("auth/logout", method: .post, query: nil, body: nil, instance: instance)
        } catch APIError.unauthorized {
            // An expired or already revoked session needs only local cleanup.
        }
        await MainActor.run {
            AuthTokenStore.shared.clearSession(for: instance)
            APIKeyStore.shared.clear(for: instance)
        }
    }

    // MARK: - API Key Session

    struct APIKeySession: Equatable {
        let apiKey: String
    }

    /// Save an API key for the given instance.
    func save(apiKey: String, for instance: InstanceProfile) {
        APIKeyStore.shared.save(apiKey: apiKey, for: instance)
    }

    /// Load an API key for the given instance.
    func load(for instance: InstanceProfile) -> APIKeySession? {
        guard let key = APIKeyStore.shared.load(for: instance) else { return nil }
        return APIKeySession(apiKey: key)
    }

    /// Clear a stored API key for the given instance.
    func clear(for instance: InstanceProfile) {
        APIKeyStore.shared.clear(for: instance)
    }

    // MARK: - Request Helpers

    /// Prepare a URLRequest for a given path and optional query using the instance baseURL,
    /// attaching JSON headers and the X-API-Key header if available.
    func makeRequest(
        path: String,
        method: String = "GET",
        query: [String: String?]? = nil,
        instance: InstanceProfile,
        jsonBody: Data? = nil
    ) throws -> URLRequest {
        guard var components = URLComponents(url: instance.baseURL, resolvingAgainstBaseURL: false) else {
            throw APIError.serverError(statusCode: 0, message: "Invalid base URL for instance: \(instance.displayName)")
        }
        components.path = path
        if let query = query {
            components.queryItems = query.compactMap { key, value in
                guard let value else { return nil }
                return URLQueryItem(name: key, value: value)
            }
        }
        guard let url = components.url else {
            throw APIError.serverError(statusCode: 0, message: "Failed to construct URL for path: \(path)")
        }

        var request = URLRequest(url: url)
        request.httpMethod = method
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")

        if let token = AuthTokenStore.shared.validSession(for: instance)?.token {
            request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
        } else if let key = APIKeyStore.shared.load(for: instance) {
            request.setValue(key, forHTTPHeaderField: "X-API-Key")
        }

        request.httpBody = jsonBody
        return request
    }

    /// Perform a request through the shared URLSession and map common auth-related errors.
    func perform(_ request: URLRequest) async throws -> (Data, HTTPURLResponse) {
        let (data, response) = try await URLSession.shared.data(for: request)
        guard let http = response as? HTTPURLResponse else {
            throw APIError.serverError(statusCode: 0, message: "Non-HTTP response")
        }
        switch http.statusCode {
        case 401:
            throw APIError.unauthorized
        case 423, 429:
            throw APIError.serverError(statusCode: http.statusCode, message: nil)
        default:
            break
        }
        return (data, http)
    }

    // MARK: - Convenience JSON decoding

    func decodeJSON<T: Decodable>(_ type: T.Type, from data: Data) throws -> T {
        let decoder = JSONDecoder()
        decoder.dateDecodingStrategy = .iso8601
        return try decoder.decode(T.self, from: data)
    }
}

private extension Data {
    var base64URLEncoded: String {
        base64EncodedString().replacingOccurrences(of: "+", with: "-")
            .replacingOccurrences(of: "/", with: "_").replacingOccurrences(of: "=", with: "")
    }
}

struct MobileSignInSection: View {
    let instance: InstanceProfile
    @Environment(\.httpClient) private var httpClient
    @Environment(\.openURL) private var openURL
    @ObservedObject private var tokens = AuthTokenStore.shared
    @State private var task: Task<Void, Never>?
    @State private var message: String?
    @State private var busy = false

    var body: some View {
        VStack(alignment: .leading, spacing: 12) {
            if let session = tokens.validSession(for: instance) {
                Text(session.email ?? "Signed in")
                Button("Sign Out / Switch Account") {
                    run { try await AuthService(httpClient: httpClient).signOut(instance: instance) }
                }
                .disabled(busy)
            } else {
                Text("Sign in with your Planify account, single sign-on, Google, or Apple when enabled on this server.")
                    .font(.footnote)
                Button(busy ? "Waiting for browser sign-in..." : "Sign In") {
                    run {
                        let service = AuthService(httpClient: httpClient)
                        let (flow, verifier) = try await service.beginSignIn(instance: instance)
                        let opened = await withCheckedContinuation { continuation in
                            openURL(flow.authorizationUrl) { continuation.resume(returning: $0) }
                        }
                        guard opened else {
                            throw APIError.serverError(statusCode: 0, message: "Could not open browser sign-in.")
                        }
                        try await service.finishSignIn(flow: flow, verifier: verifier, instance: instance)
                    }
                }
                .disabled(busy)
                if busy {
                    Text("Complete sign-in in your browser, then return here.")
                    Button("Cancel") { task?.cancel() }
                }
            }
            if let message { Text(message).foregroundColor(.red) }
        }
        .onDisappear { task?.cancel() }
        .onChange(of: instance.id) { _ in task?.cancel(); message = nil }
    }

    private func run(_ operation: @escaping @MainActor () async throws -> Void) {
        busy = true
        message = nil
        task = Task { @MainActor in
            defer { busy = false }
            do { try await operation() }
            catch is CancellationError { }
            catch { message = error.localizedDescription }
        }
    }
}

// MARK: - URL helpers
private extension URL {
    func asPathAndQuery() -> (String, [String: String?]?) {
        let components = URLComponents(url: self, resolvingAgainstBaseURL: false)
        let queryItems = components?.queryItems ?? []
        let query: [String: String?]? = queryItems.isEmpty ? nil :
            Dictionary(uniqueKeysWithValues: queryItems.map { ($0.name, $0.value) })
        return (components?.path ?? path, query)
    }
}

// MARK: - APIKeyStore (singleton)
/// A Keychain-backed store for API keys.
final class APIKeyStore: ObservableObject {
    static let shared = APIKeyStore()
    private init() {}
    @Published private(set) var revision = 0

    // In-memory cache for quick access; source of truth is Keychain
    private var cache: [String: String] = [:]

    private let service: String = (Bundle.main.bundleIdentifier ?? "com.example.app") + ".apikey"

    /// Persist an API key for an instance.
    func save(apiKey: String, for instance: InstanceProfile) {
        let account = storageKey(for: instance)
        cache[account] = apiKey
        let data = Data(apiKey.utf8)

        let query: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: service,
            kSecAttrAccount as String: account
        ]

        let attributes: [String: Any] = [
            kSecValueData as String: data
        ]

        let status: OSStatus
        if keychainItemExists(query: query) {
            status = SecItemUpdate(query as CFDictionary, attributes as CFDictionary)
        } else {
            var addQuery = query
            addQuery[kSecValueData as String] = data
            status = SecItemAdd(addQuery as CFDictionary, nil)
        }

        if status != errSecSuccess {
            DebugLogger.error("APIKeyStore: keychain save error: \(status)")
        }
        revision += 1
    }

    /// Load an API key for an instance.
    func load(for instance: InstanceProfile) -> String? {
        let account = storageKey(for: instance)
        if let cached = cache[account] { return cached }

        let query: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: service,
            kSecAttrAccount as String: account,
            kSecReturnData as String: true,
            kSecMatchLimit as String: kSecMatchLimitOne
        ]

        var item: CFTypeRef?
        let status = SecItemCopyMatching(query as CFDictionary, &item)
        guard status == errSecSuccess, let data = item as? Data, let key = String(data: data, encoding: .utf8) else {
            if status != errSecItemNotFound {
                DebugLogger.error("APIKeyStore: keychain load error: \(status)")
            }
            return nil
        }
        cache[account] = key
        return key
    }

    /// Clear the API key for an instance.
    func clear(for instance: InstanceProfile) {
        let account = storageKey(for: instance)
        cache.removeValue(forKey: account)

        let query: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: service,
            kSecAttrAccount as String: account
        ]

        let status = SecItemDelete(query as CFDictionary)
        if status != errSecSuccess && status != errSecItemNotFound {
            DebugLogger.error("APIKeyStore: keychain delete error: \(status)")
        }
        revision += 1
    }

    private func storageKey(for instance: InstanceProfile) -> String {
        return instance.baseURL.absoluteString
    }

    private func keychainItemExists(query: [String: Any]) -> Bool {
        var item: CFTypeRef?
        let status = SecItemCopyMatching(query as CFDictionary, &item)
        return status == errSecSuccess
    }
}
