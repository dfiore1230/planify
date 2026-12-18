import SwiftUI

@main
struct PlanifyApp: App {
    @StateObject private var instanceStore: InstanceStore
    @StateObject private var authStore = AuthTokenStore.shared
    @StateObject private var appSettings = AppSettings.shared
    @State private var httpClient: HTTPClient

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
            _instanceStore = StateObject(wrappedValue: InstanceStore(uiTestInstance: instance))
            let config = URLSessionConfiguration.ephemeral
            config.protocolClasses = [UITestURLProtocol.self]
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
