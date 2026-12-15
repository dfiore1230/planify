#if canImport(XCTest)
import XCTest
@testable import Planify

final class AuthTokenStoreTests: XCTestCase {
    func testSecureSaveVerifiesKeychainPersistence() throws {
        let instance = InstanceProfile(
            id: UUID(), displayName: "Secure storage",
            baseURL: URL(string: "https://secure-storage.example.test/api")!,
            environment: .dev, authMethod: .sanctum, authEndpoints: nil,
            featureFlags: [:], minAppVersion: nil, rateLimits: nil, tokenIdentifier: nil, theme: nil)
        defer { AuthTokenStore.shared.clearSession(for: instance) }
        let session = AuthSession(token: "pm_test-session", expiryDate: Date().addingTimeInterval(3600), email: "member@example.test")
        try AuthTokenStore.shared.saveSecurely(session: session, for: instance)
        XCTAssertEqual(AuthTokenStore.shared.validSession(for: instance), session)
    }

    func testSessionTokenIsNotStoredInUserDefaults() {
        let instance = InstanceProfile(
            id: UUID(),
            displayName: "Test",
            baseURL: URL(string: "https://auth-token-store.example.test")!,
            environment: .dev,
            authMethod: .sanctum,
            authEndpoints: nil,
            featureFlags: [:],
            minAppVersion: nil,
            rateLimits: nil,
            tokenIdentifier: nil,
            theme: nil
        )
        let store = AuthTokenStore.shared
        let defaults = UserDefaults.standard
        let defaultsKey = "authSessions_v1"

        store.clearSession(for: instance)
        store.save(session: AuthSession(token: "private-token", expiryDate: nil), for: instance)

        XCTAssertEqual(store.token(for: instance), "private-token")
        XCTAssertNil(defaults.data(forKey: defaultsKey))

        store.clearSession(for: instance)
    }
}
#endif
