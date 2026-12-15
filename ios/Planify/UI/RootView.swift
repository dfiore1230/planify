import SwiftUI

struct RootView: View {
    @EnvironmentObject var instanceStore: InstanceStore
    @Environment(\.theme) private var theme
    @ObservedObject private var tokens = AuthTokenStore.shared
    @ObservedObject private var apiKeys = APIKeyStore.shared

    var body: some View {
        Group {
            if instanceStore.activeInstance == nil {
                InstanceOnboardingPlaceholder()
            } else if let instance = instanceStore.activeInstance,
                      tokens.validSession(for: instance) == nil,
                      APIKeyStore.shared.load(for: instance) == nil {
                NavigationStack {
                    Form {
                        Section(instance.displayName) {
                            MobileSignInSection(instance: instance)
                        }
                        Section {
                            NavigationLink("Server Settings") { SettingsView() }
                        }
                    }
                    .navigationTitle("Sign In")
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
    @Environment(\.theme) private var theme
    @Environment(\.httpClient) private var httpClient
    @Environment(\.scenePhase) private var scenePhase
    let instance: InstanceProfile
    @State private var permissions: MobilePermissions?
    @State private var error: String?
    @State private var refreshID = 0

    var body: some View {
        TabView {
            EventsListView(canManageResources: permissions?.resourcesManage == true)
                .tabItem {
                    Label("Events", systemImage: "calendar")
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

            SettingsView()
                .tabItem {
                    Label("Settings", systemImage: "gearshape")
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

struct MobileAccountResponse: Decodable {
    let permissions: MobilePermissions
}

struct MobilePermissions: Decodable {
    let resourcesView: Bool
    let resourcesManage: Bool
    let ticketsScan: Bool
}
