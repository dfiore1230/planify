import SwiftUI

struct RootView: View {
    @EnvironmentObject var instanceStore: InstanceStore
    @Environment(\.theme) private var theme
    @ObservedObject private var tokens = AuthTokenStore.shared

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
                MainTabView()
                    .id(tokens.session(for: instance)?.token)
            }
        }
        .accentColor(theme.accent)
        .ignoresSafeArea(.keyboard, edges: .bottom)
    }
}

struct MainTabView: View {
    @Environment(\.theme) private var theme

    var body: some View {
        TabView {
            EventsListView()
                .tabItem {
                    Label("Events", systemImage: "calendar")
                }
            
            VenueListView()
                .tabItem {
                    Label("Venues", systemImage: "building.2")
                }
            
            TicketListView()
                .tabItem {
                    Label("Tickets", systemImage: "ticket")
                }

            SettingsView()
                .tabItem {
                    Label("Settings", systemImage: "gearshape")
                }
        }
        .tint(theme.primary)
    }
}
