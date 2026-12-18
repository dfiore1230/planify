import Foundation
import Combine
import Security

// DebugLogger mirrors output to the Xcode console even when stdout/stderr
// are not presented as a TTY (e.g., when running under the debugger).
// Using it here keeps token store diagnostics visible during debugging sessions.

struct AuthSession: Codable, Equatable {
    let token: String
    let expiryDate: Date?
    var email: String? = nil
}

final class AuthTokenStore: ObservableObject {
    static let shared = AuthTokenStore()

    @Published private var sessions: [UUID: AuthSession] {
        didSet { persist() }
    }

    private static let storageKey = "authSessions_v1"
    private static let keychainService = (Bundle.main.bundleIdentifier ?? "com.planify.app") + ".authSessions"
    private static let keychainAccount = "sessions"

    private init() {
        self.sessions = AuthTokenStore.loadPersisted()
    }

    func token(for instance: InstanceProfile) -> String? {
        session(for: instance)?.token
    }

    func session(for instance: InstanceProfile) -> AuthSession? {
        sessions[identifier(for: instance)]
    }

    func save(session: AuthSession, for instance: InstanceProfile) {
        sessions[identifier(for: instance)] = session
    }

    func saveSecurely(session: AuthSession, for instance: InstanceProfile) throws {
        save(session: session, for: instance)
        var item: CFTypeRef?
        let status = SecItemCopyMatching(Self.readKeychainQuery as CFDictionary, &item)
        guard status == errSecSuccess, let data = item as? Data,
              Self.decode(data)[identifier(for: instance)] == session else {
            clearSession(for: instance)
            throw NSError(domain: "Planify.Keychain", code: Int(status),
                          userInfo: [NSLocalizedDescriptionKey: "Could not securely save sign-in. Please try again."])
        }
    }

    func clearSession(for instance: InstanceProfile) {
        sessions.removeValue(forKey: identifier(for: instance))
    }

    func refreshAfterBrowserSignIn() {
        objectWillChange.send()
    }
    
    func validSession(for instance: InstanceProfile) -> AuthSession? {
        guard let session = session(for: instance) else { return nil }
        if let expiry = session.expiryDate {
            let expired = expiry < Date()
            DebugLogger.log("AuthTokenStore: session found (expired=\(expired)) for \(identifier(for: instance))")
        } else {
            DebugLogger.log("AuthTokenStore: session found (no expiry) for \(identifier(for: instance))")
        }
        if let expiry = session.expiryDate, expiry < Date() {
            return nil
        }
        return session
    }

    private func identifier(for instance: InstanceProfile) -> UUID {
        if let tokenIdentifier = instance.tokenIdentifier, let uuid = UUID(uuidString: tokenIdentifier) {
            return uuid
        }
        return instance.id
    }

    private func persist() {
        do {
            let data = try JSONEncoder().encode(sessions)
            let query = Self.baseKeychainQuery
            let attributes: [String: Any] = [
                kSecValueData as String: data,
                kSecAttrAccessible as String: kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
            ]
            let status: OSStatus
            if Self.keychainItemExists(query: query) {
                status = SecItemUpdate(query as CFDictionary, attributes as CFDictionary)
            } else {
                var addQuery = query
                addQuery[kSecValueData as String] = data
                addQuery[kSecAttrAccessible as String] = kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
                status = SecItemAdd(addQuery as CFDictionary, nil)
            }
            if status == errSecSuccess {
                UserDefaults.standard.removeObject(forKey: Self.storageKey)
            } else {
                DebugLogger.error("AuthTokenStore: keychain save error: \(status)")
            }
        } catch {
            DebugLogger.error("AuthTokenStore: failed to encode auth sessions: \(error)")
        }
    }

    private static func loadPersisted() -> [UUID: AuthSession] {
        var item: CFTypeRef?
        let status = SecItemCopyMatching(readKeychainQuery as CFDictionary, &item)
        if status == errSecSuccess, let data = item as? Data {
            return decode(data)
        }

        if status != errSecItemNotFound {
            DebugLogger.error("AuthTokenStore: keychain load error: \(status)")
        }

        guard let legacyData = UserDefaults.standard.data(forKey: storageKey) else {
            return [:]
        }
        let legacySessions = decode(legacyData)
        guard !legacySessions.isEmpty else { return [:] }

        do {
            let data = try JSONEncoder().encode(legacySessions)
            var addQuery = baseKeychainQuery
            addQuery[kSecValueData as String] = data
            addQuery[kSecAttrAccessible as String] = kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
            let migrationStatus = SecItemAdd(addQuery as CFDictionary, nil)
            if migrationStatus == errSecSuccess {
                UserDefaults.standard.removeObject(forKey: storageKey)
            } else {
                DebugLogger.error("AuthTokenStore: keychain migration error: \(migrationStatus)")
            }
        } catch {
            DebugLogger.error("AuthTokenStore: failed to encode legacy auth sessions: \(error)")
        }
        return legacySessions
    }

    private static var baseKeychainQuery: [String: Any] {
        [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: keychainService,
            kSecAttrAccount as String: keychainAccount
        ]
    }

    private static var readKeychainQuery: [String: Any] {
        var query = baseKeychainQuery
        query[kSecReturnData as String] = true
        query[kSecMatchLimit as String] = kSecMatchLimitOne
        return query
    }

    private static func keychainItemExists(query: [String: Any]) -> Bool {
        var item: CFTypeRef?
        return SecItemCopyMatching(query as CFDictionary, &item) == errSecSuccess
    }

    private static func decode(_ data: Data) -> [UUID: AuthSession] {
        do {
            return try JSONDecoder().decode([UUID: AuthSession].self, from: data)
        } catch {
            DebugLogger.error("AuthTokenStore: failed to decode auth sessions: \(error)")
            return [:]
        }
    }
}
