import SwiftUI

@main
struct PlanifyApp: App {
    @StateObject private var instanceStore: InstanceStore
    @StateObject private var authStore = AuthTokenStore.shared
    @StateObject private var appSettings = AppSettings.shared
    @State private var httpClient: HTTPClient
    private var discoveryTestSession: URLSession?

    init() {
        #if DEBUG
        if ProcessInfo.processInfo.arguments.contains("--uitesting"),
           ProcessInfo.processInfo.environment["UITEST_ACCOUNT"] != nil {
            let instance = InstanceProfile(
                id: UUID(), displayName: "UI Test Server",
                baseURL: URL(string: "https://planify.invalid/api")!,
                environment: .dev, authMethod: .sanctum, authEndpoints: nil,
                featureFlags: [:], minAppVersion: nil, rateLimits: nil,
                tokenIdentifier: nil, theme: nil
            )
            let testInstance = ProcessInfo.processInfo.environment["UITEST_ACCOUNT"] == "anonymous" ? nil : instance
            _instanceStore = StateObject(wrappedValue: InstanceStore(uiTestInstance: testInstance))
            let config = URLSessionConfiguration.ephemeral
            config.protocolClasses = [UITestURLProtocol.self]
            discoveryTestSession = URLSession(configuration: config)
            _httpClient = State(initialValue: HTTPClient(urlSession: URLSession(configuration: config)))
            return
        }
        #endif
        _instanceStore = StateObject(wrappedValue: InstanceStore())
        _httpClient = State(initialValue: HTTPClient(tokenProvider: { instance in
            AuthTokenStore.shared.token(for: instance)
        }))
    }

    var body: some Scene {
        WindowGroup {
            ThemeProvider(instanceStore: instanceStore) {
                appRoot
                    .environmentObject(instanceStore)
                    .environmentObject(authStore)
                    .environmentObject(appSettings)
                    .environment(\.httpClient, httpClient)
                    .transformEnvironment(\.discoverySession) { session in
                        if let discoveryTestSession { session = discoveryTestSession }
                    }
                    .onOpenURL { url in
                        guard url.scheme == "planify",
                              url.host == "auth",
                              url.path == "/complete" else { return }
                        authStore.refreshAfterBrowserSignIn()
                    }
            }
        }
    }

    @ViewBuilder private var appRoot: some View {
        #if DEBUG
        if ProcessInfo.processInfo.arguments.contains("--uitesting"),
           ProcessInfo.processInfo.environment["UITEST_ACCOUNT"] != nil,
           let instance = instanceStore.activeInstance {
            MainTabView(instance: instance)
        } else {
            RootView()
        }
        #else
        RootView()
        #endif
    }

    #if DEBUG
    private final class UITestURLProtocol: URLProtocol {
        override class func canInit(with request: URLRequest) -> Bool { true }
        override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }

        override func startLoading() {
            let account = ProcessInfo.processInfo.environment["UITEST_ACCOUNT"]
            let path = request.url?.path
            let body: String
            let status: Int
            switch path {
            case "/events":
                let scenario = ProcessInfo.processInfo.environment["UITEST_DISCOVERY"]
                let date = ISO8601DateFormatter().string(from: Date().addingTimeInterval(2 * 86400))
                if request.url?.host != "directory.planifyproject.com" {
                    body = #"{"error":"Unexpected directory host"}"#
                    status = 400
                } else if scenario == "error" {
                    body = #"{"error":"Unavailable"}"#
                    status = 503
                } else if scenario == "empty" {
                    body = #"{"data":[],"meta":{"sources":1,"unavailable_sources":0,"truncated":false}}"#
                    status = 200
                } else {
                    body = """
                    {"data":[{"id":"concert","name":"Jazz in the Garden","starts_at":"\(date)",
                    "timezone":"America/New_York","city":"Albany","state":"NY","source":"events.example.com",
                    "url":"https://events.example.com/jazz"}],
                    "meta":{"sources":2,"unavailable_sources":1,"truncated":false}}
                    """
                    status = 200
                }
            case "/api/auth/me":
                switch account {
                case "manager":
                    body = #"{"permissions":{"resources_view":true,"resources_manage":true,"tickets_scan":true,"reports_view":true}}"#
                    status = 200
                case "scanner":
                    body = #"{"permissions":{"resources_view":false,"resources_manage":false,"tickets_scan":true}}"#
                    status = 200
                case "viewer":
                    body = #"{"permissions":{"resources_view":true,"resources_manage":false,"tickets_scan":false}}"#
                    status = 200
                default:
                    body = #"{"error":"Permissions unavailable"}"#
                    status = 503
                }
            case "/api/events" where ProcessInfo.processInfo.environment["UITEST_EVENT"] == "1":
                let canScan = account == "manager" ? "true" : "false"
                body = """
                {"data":[{"id":"test-event","name":"A Night Together",
                "starts_at":"2030-06-10T18:00:00Z","ends_at":"2030-06-10T21:00:00Z",
                "permissions":{"can_edit":false,"can_clone":false,"can_delete":false,
                "can_transfer_owner":false,"can_scan":\(canScan)}}]}
                """
                status = 200
            case "/api/events", "/api/tickets", "/api/venues":
                body = #"{"data":[]}"#
                status = 200
            default:
                body = #"{"error":"Unexpected UI test request"}"#
                status = 404
            }
            guard let url = request.url,
                  let response = HTTPURLResponse(url: url, statusCode: status, httpVersion: nil,
                                                 headerFields: ["Content-Type": "application/json"]) else {
                client?.urlProtocol(self, didFailWithError: URLError(.badURL))
                return
            }
            client?.urlProtocol(self, didReceive: response, cacheStoragePolicy: .notAllowed)
            client?.urlProtocol(self, didLoad: Data(body.utf8))
            client?.urlProtocolDidFinishLoading(self)
        }

        override func stopLoading() {}
    }
    #endif
}
