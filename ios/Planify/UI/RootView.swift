import SwiftUI

struct RootView: View {
    @EnvironmentObject var instanceStore: InstanceStore
    @Environment(\.theme) private var theme
    @ObservedObject private var tokens = AuthTokenStore.shared
    @ObservedObject private var apiKeys = APIKeyStore.shared

    var body: some View {
        Group {
            if instanceStore.activeInstance == nil ||
                (instanceStore.activeInstance.map {
                    tokens.validSession(for: $0) == nil && apiKeys.load(for: $0) == nil
                } ?? true) {
                TabView {
                    DiscoverView()
                        .tabItem { Label("Discover", systemImage: "magnifyingglass") }
                    SettingsView()
                        .tabItem { Label("Settings", systemImage: "gearshape") }
                }
            } else if let instance = instanceStore.activeInstance {
                MainTabView(instance: instance)
                    .id(instance.id)
                    .id(tokens.session(for: instance)?.token)
                    .id(apiKeys.revision)
            }
        }
        .accentColor(theme.accent)
        .ignoresSafeArea(.keyboard, edges: .bottom)
    }
}

struct MainTabView: View {
    @EnvironmentObject private var appSettings: AppSettings
    @Environment(\.theme) private var theme
    @Environment(\.httpClient) private var httpClient
    @Environment(\.scenePhase) private var scenePhase
    @Environment(\.horizontalSizeClass) private var horizontalSizeClass
    let instance: InstanceProfile
    @State private var permissions: MobilePermissions?
    @State private var error: String?
    @State private var refreshID = 0
    @State private var selectedSection: MainSection? = .events

    var body: some View {
        Group {
            if horizontalSizeClass == .regular {
                NavigationSplitView {
                    tabletSidebar
                        .navigationSplitViewColumnWidth(min: 190, ideal: 240, max: 280)
                } detail: {
                    tabletDetail
                }
                .navigationSplitViewStyle(.balanced)
            } else {
                phoneTabs
            }
        }
        .tint(theme.primary)
        .safeAreaInset(edge: .top) {
            if let error {
                HStack {
                    Text("Unable to load permissions: \(error)").font(.caption)
                    Button("Retry") { refreshID += 1 }
                }.padding(8)
            }
        }
        .task(id: refreshID) {
            if scenePhase == .active { await loadPermissions() }
        }
        .onChange(of: scenePhase) { phase in
            if phase == .active { refreshID += 1 }
        }
        .onChange(of: permissions?.resourcesView) { canViewResources in
            if canViewResources != true, selectedSection == .venues || selectedSection == .tickets {
                selectedSection = .events
            }
        }
        .onChange(of: permissions?.reportsView) { canViewReports in
            if canViewReports != true, selectedSection == .reports {
                selectedSection = .events
            }
        }
    }

    private var phoneTabs: some View {
        TabView {
            EventsListView(canManageResources: permissions?.resourcesManage == true)
                .tabItem {
                    Label(appSettings.startScreen == "today" ? "Today" : "Events", systemImage: "calendar")
                }

            DiscoverView()
                .tabItem {
                    Label("Discover", systemImage: "magnifyingglass")
                }

            if permissions?.resourcesView == true {
                VenueListView(canManageResources: permissions?.resourcesManage == true)
                    .tabItem {
                        Label("Venues", systemImage: "building.2")
                    }

                TicketListView(canManageResources: permissions?.resourcesManage == true, canScan: permissions?.ticketsScan == true)
                    .tabItem {
                        Label("Tickets", systemImage: "ticket")
                    }
            }

            if permissions?.reportsView == true {
                ReportsView()
                    .tabItem {
                        Label("Reports", systemImage: "chart.bar")
                    }
            }
            SettingsView()
                .tabItem {
                    Label("Settings", systemImage: "gearshape")
                }
        }
    }

    private var tabletSidebar: some View {
        List(selection: $selectedSection) {
            NavigationLink(value: MainSection.discover) {
                Label("Discover", systemImage: "magnifyingglass")
            }
            NavigationLink(value: MainSection.events) {
                Label(appSettings.startScreen == "today" ? "Today" : "Events", systemImage: "calendar")
            }
            .accessibilityIdentifier("TabletEventsNavigation")

            if permissions?.resourcesView == true {
                NavigationLink(value: MainSection.venues) {
                    Label("Venues", systemImage: "building.2")
                }
                .accessibilityIdentifier("TabletVenuesNavigation")
                NavigationLink(value: MainSection.tickets) {
                    Label("Tickets", systemImage: "ticket")
                }
                .accessibilityIdentifier("TabletTicketsNavigation")
            }

            if permissions?.reportsView == true {
                NavigationLink(value: MainSection.reports) {
                    Label("Reports", systemImage: "chart.bar")
                }
                .accessibilityIdentifier("TabletReportsNavigation")
            }

            NavigationLink(value: MainSection.settings) {
                Label("Settings", systemImage: "gearshape")
            }
            .accessibilityIdentifier("TabletSettingsNavigation")
        }
        .navigationTitle("Planify")
    }

    @ViewBuilder
    private var tabletDetail: some View {
        switch selectedSection ?? .events {
        case .discover:
            DiscoverView()
        case .events:
            EventsListView(canManageResources: permissions?.resourcesManage == true)
        case .venues:
            if permissions?.resourcesView == true {
                VenueListView(canManageResources: permissions?.resourcesManage == true)
            } else {
                EventsListView(canManageResources: permissions?.resourcesManage == true)
            }
        case .tickets:
            if permissions?.resourcesView == true {
                TicketListView(canManageResources: permissions?.resourcesManage == true, canScan: permissions?.ticketsScan == true)
            } else {
                EventsListView(canManageResources: permissions?.resourcesManage == true)
            }
        case .reports:
            if permissions?.reportsView == true {
                ReportsView()
            } else {
                EventsListView(canManageResources: permissions?.resourcesManage == true)
            }
        case .settings:
            SettingsView()
        }
    }

    @MainActor private func loadPermissions() async {
        permissions = nil
        error = nil
        do {
            let response: MobileAccountResponse = try await httpClient.request(
                "auth/me", method: .get, query: nil, body: nil, instance: instance)
            try Task.checkCancellation()
            permissions = response.permissions
            error = nil
        } catch is CancellationError {
        } catch {
            guard !Task.isCancelled else { return }
            permissions = nil
            self.error = error.localizedDescription
        }
    }
}

private enum MainSection: Hashable {
    case discover
    case events
    case venues
    case tickets
    case reports
    case settings
}

struct MobileAccountResponse: Decodable {
    let permissions: MobilePermissions
}

struct MobilePermissions: Decodable {
    let resourcesView: Bool
    let resourcesManage: Bool
    let ticketsScan: Bool
    let reportsView: Bool

    private enum CodingKeys: String, CodingKey {
        case resourcesView
        case resourcesManage
        case ticketsScan
        case reportsView
    }

    init(from decoder: Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        resourcesView = try container.decode(Bool.self, forKey: .resourcesView)
        resourcesManage = try container.decode(Bool.self, forKey: .resourcesManage)
        ticketsScan = try container.decode(Bool.self, forKey: .ticketsScan)
        reportsView = try container.decodeIfPresent(Bool.self, forKey: .reportsView) ?? false
    }
}
