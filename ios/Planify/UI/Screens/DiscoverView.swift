import Combine
import CoreLocation
import SwiftUI

private struct DirectoryResponse: Decodable {
    let data: [DirectoryEvent]
    let meta: Metadata

    struct Metadata: Decodable {
        let sources: Int
        let unavailable_sources: Int
        let truncated: Bool
    }
}

struct DirectoryEvent: Decodable, Identifiable {
    let eventID: String
    let name: String
    let starts_at: String
    let city: String?
    let state: String?
    let source: String
    let url: URL
    let timezone: String?
    let distance_km: Double?
    var id: String { "\(source):\(eventID)" }
    var startDate: Date? {
        let formatter = ISO8601DateFormatter()
        if let date = formatter.date(from: starts_at) { return date }
        formatter.formatOptions.insert(.withFractionalSeconds)
        return formatter.date(from: starts_at)
    }

    var calendar: Calendar {
        var calendar = Calendar(identifier: .gregorian)
        calendar.timeZone = timezone.flatMap(TimeZone.init(identifier:)) ?? .current
        return calendar
    }

    var place: String {
        let parts = [city, state].compactMap { $0?.trimmingCharacters(in: .whitespacesAndNewlines) }
            .filter { !$0.isEmpty }
        return parts.isEmpty ? "See event page for location" : parts.joined(separator: ", ")
    }

    private enum CodingKeys: String, CodingKey {
        case eventID = "id"
        case name, starts_at, city, state, source, url, timezone, distance_km
    }
}

enum DiscoverDateFilter: String, CaseIterable, Identifiable {
    case anytime = "Anytime"
    case today = "Today"
    case weekend = "This weekend"
    case week = "Next 7 days"

    var id: String { rawValue }

    func includes(_ event: DirectoryEvent, now: Date = Date()) -> Bool {
        guard self != .anytime else { return true }
        guard let date = event.startDate else { return false }
        let calendar = event.calendar
        switch self {
        case .anytime: return true
        case .today: return calendar.isDate(date, inSameDayAs: now)
        case .week:
            guard let end = calendar.date(byAdding: .day, value: 7, to: now) else { return false }
            return date >= now && date < end
        case .weekend:
            let interval = calendar.dateIntervalOfWeekend(containing: now)
                ?? calendar.nextWeekend(startingAfter: now)
            guard let interval else { return false }
            return date >= max(now, interval.start) && date < interval.end
        }
    }
}

enum DiscoverDistance {
    static func unit(for locale: Locale) -> UnitLength {
        let system = locale.measurementSystem
        return system == .us || system == .uk ? .miles : .kilometers
    }

    static func kilometers(_ value: Double, locale: Locale) -> Double {
        Measurement(value: value, unit: unit(for: locale)).converted(to: .kilometers).value
    }

    static func display(kilometers: Double, locale: Locale) -> String {
        let formatter = MeasurementFormatter()
        formatter.locale = locale
        formatter.unitOptions = .providedUnit
        formatter.unitStyle = .short
        formatter.numberFormatter.maximumFractionDigits = 0
        return formatter.string(from: Measurement(value: kilometers, unit: UnitLength.kilometers)
            .converted(to: unit(for: locale)))
    }
}

private final class DirectoryRedirectDelegate: NSObject, URLSessionTaskDelegate {
    func urlSession(_ session: URLSession, task: URLSessionTask,
                    willPerformHTTPRedirection response: HTTPURLResponse,
                    newRequest request: URLRequest,
                    completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}

private struct DiscoverySessionKey: EnvironmentKey {
    static let defaultValue: URLSession = {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.timeoutIntervalForRequest = 20
        configuration.timeoutIntervalForResource = 25
        return URLSession(configuration: configuration, delegate: DirectoryRedirectDelegate(), delegateQueue: nil)
    }()
}

extension EnvironmentValues {
    var discoverySession: URLSession {
        get { self[DiscoverySessionKey.self] }
        set { self[DiscoverySessionKey.self] = newValue }
    }
}

private final class DiscoverLocation: NSObject, ObservableObject, CLLocationManagerDelegate {
    @Published var location: CLLocation?
    @Published var error: String?
    @Published private(set) var locating = false
    private let manager = CLLocationManager()
    private var requested = false

    override init() {
        super.init()
        manager.delegate = self
        manager.desiredAccuracy = kCLLocationAccuracyKilometer
    }

    func locate() {
        error = nil
        locating = true
        requested = true
        switch manager.authorizationStatus {
        case .notDetermined:
            manager.requestWhenInUseAuthorization()
        case .authorizedAlways, .authorizedWhenInUse:
            manager.requestLocation()
        default:
            requested = false
            locating = false
            error = "Location is unavailable. Search by city instead."
        }
    }

    func locationManagerDidChangeAuthorization(_ manager: CLLocationManager) {
        guard requested else { return }
        switch manager.authorizationStatus {
        case .authorizedAlways, .authorizedWhenInUse:
            manager.requestLocation()
        case .denied, .restricted:
            requested = false
            locating = false
            error = "Location access is off. Search by city instead."
        default:
            break
        }
    }

    func locationManager(_ manager: CLLocationManager, didUpdateLocations locations: [CLLocation]) {
        requested = false
        locating = false
        location = locations.last
    }

    func locationManager(_ manager: CLLocationManager, didFailWithError error: Error) {
        requested = false
        locating = false
        self.error = "Unable to get your location. Search by city instead."
    }
}

struct DiscoverView: View {
    @EnvironmentObject private var appSettings: AppSettings
    @Environment(\.theme) private var theme
    @Environment(\.discoverySession) private var session
    @Environment(\.locale) private var locale
    private let directoryURL = URL(string: "https://directory.planifyproject.com/events")!
    @StateObject private var location = DiscoverLocation()
    @State private var city = ""
    @State private var events: [DirectoryEvent] = []
    @State private var notice: String?
    @State private var error: String?
    @State private var loading = false
    @State private var searched = false
    @State private var dateFilter: DiscoverDateFilter = .anytime
    @State private var radius = 50
    @State private var selectedEvent: DirectoryEvent?
    @State private var lastCoordinates: CLLocationCoordinate2D?
    @State private var lastCity = ""
    @State private var resultsTitle = "Upcoming events"
    @State private var nameQuery = ""

    private var palette: AppearancePreset { appSettings.appearancePreset }
    private var visibleEvents: [DirectoryEvent] {
        events.filter {
            dateFilter.includes($0) &&
                (nameQuery.isEmpty || $0.name.localizedCaseInsensitiveContains(nameQuery))
        }
    }

    var body: some View {
        NavigationStack {
            ScrollView {
                VStack(alignment: .leading, spacing: 24) {
                    VStack(alignment: .leading, spacing: 8) {
                        Text("Find your next\n\"glad I went.\"")
                            .font(.largeTitle.bold())
                            .fixedSize(horizontal: false, vertical: true)
                        Text("Explore public events near you, or see what's happening somewhere new.")
                            .foregroundStyle(.secondary)
                    }
                    searchControls
                    filters
                    results
                    Label("Searches go to Planify. Your location is shared only when you choose. Browsing never requires signing in.",
                          systemImage: "hand.raised")
                        .font(.footnote)
                        .foregroundStyle(.secondary)
                }
                .frame(maxWidth: 1000)
                .padding()
                .frame(maxWidth: .infinity)
            }
            .background(palette.page)
            .foregroundStyle(palette.ink)
            .scrollDismissesKeyboard(.interactively)
            .refreshable {
                await search(near: lastCoordinates, cityOverride: lastCity)
            }
            .navigationTitle("Discover")
            .navigationBarTitleDisplayMode(.inline)
            .sheet(item: $selectedEvent) { event in
                NavigationStack {
                    ScrollView {
                        VStack(alignment: .leading, spacing: 24) {
                            Label("MAKE A PLAN", systemImage: "ticket")
                                .font(.caption.weight(.semibold))
                                .foregroundStyle(.secondary)
                            Text(event.name).font(.largeTitle.bold())
                            Label(eventDate(event, detailed: true), systemImage: "calendar")
                            Label(event.place, systemImage: "mappin.and.ellipse")
                            Divider()
                            Text("Hosted on \(event.source)").font(.subheadline.weight(.semibold))
                            Text("Visit the event's website for the full details, availability and ticket options. Booking is handled by the event organizer.")
                                .foregroundStyle(.secondary)
                            Link(destination: event.url) {
                                Label("View event & tickets", systemImage: "arrow.up.right")
                                    .frame(maxWidth: .infinity, minHeight: 44)
                            }
                            .buttonStyle(.borderedProminent)
                            ShareLink(item: event.url) {
                                Label("Share event", systemImage: "square.and.arrow.up")
                            }
                        }
                        .padding(24)
                    }
                    .navigationTitle("Event preview")
                    .navigationBarTitleDisplayMode(.inline)
                    .toolbar {
                        ToolbarItem(placement: .confirmationAction) {
                            Button("Done") { selectedEvent = nil }
                        }
                    }
                }
            }
            .task {
                if !searched { await search(near: nil) }
            }
            .onChange(of: location.location?.timestamp) { _ in
                if let coordinates = location.location?.coordinate {
                    Task { await search(near: coordinates) }
                }
            }
            .tint(theme.primary)
        }
    }

    private var searchControls: some View {
        VStack(alignment: .leading, spacing: 14) {
            Label("WHERE DO YOU WANT TO GO?", systemImage: "mappin.and.ellipse")
                .font(.caption.weight(.semibold))
                .foregroundStyle(.secondary)
            HStack {
                TextField("City", text: $city)
                    .submitLabel(.search)
                    .onSubmit { Task { await search(near: nil) } }
                    .accessibilityHint("Leave blank to browse all public events")
                Button { Task { await search(near: nil) } } label: {
                    Image(systemName: "arrow.right").frame(minWidth: 44, minHeight: 44)
                }
                .buttonStyle(.borderedProminent)
                .accessibilityLabel("Search by city")
            }
            Divider()
            ViewThatFits(in: .horizontal) {
                HStack { nearbyButton; Spacer(); radiusPicker }
                VStack(alignment: .leading, spacing: 12) { nearbyButton; radiusPicker }
            }
            Text("Search a city, use your location, or leave the city blank to explore all events.")
                .font(.footnote)
                .foregroundStyle(.secondary)
        }
        .padding(18)
        .background(palette.surface, in: RoundedRectangle(cornerRadius: 20))
        .disabled(loading || location.locating)
    }

    private var nearbyButton: some View {
        Button {
            location.locate()
        } label: {
            Label(location.locating ? "Finding your location..." : "Use my location",
                  systemImage: "location")
                .frame(minHeight: 44)
        }
    }

    private var radiusPicker: some View {
        Picker("Search radius", selection: $radius) {
            ForEach([10, 25, 50, 100], id: \.self) { value in
                Text("Within \(distanceLabel(value))").tag(value)
            }
        }
        .pickerStyle(.menu)
    }

    private var filters: some View {
        VStack(alignment: .leading, spacing: 12) {
            ScrollView(.horizontal, showsIndicators: false) {
                HStack {
                    ForEach(DiscoverDateFilter.allCases) { filter in
                        Button {
                            dateFilter = filter
                        } label: {
                            Text(filter.rawValue)
                                .font(.subheadline.weight(.semibold))
                                .padding(.horizontal, 16)
                                .frame(minHeight: 44)
                                .background(dateFilter == filter ? palette.ink : palette.surface, in: Capsule())
                                .foregroundStyle(dateFilter == filter ? palette.page : palette.ink)
                        }
                        .buttonStyle(.plain)
                        .accessibilityAddTraits(dateFilter == filter ? .isSelected : [])
                    }
                }
            }
            if !events.isEmpty {
                HStack {
                    Image(systemName: "magnifyingglass").foregroundStyle(.secondary)
                    TextField("Filter results by event name", text: $nameQuery)
                        .autocorrectionDisabled()
                }
                .padding(14)
                .background(palette.surface, in: RoundedRectangle(cornerRadius: 14))
            }
        }
    }

    @ViewBuilder private var results: some View {
        if loading {
            stateCard(icon: "sparkle.magnifyingglass", title: "Finding something worth going to",
                      message: "Looking for public events across participating communities.") {
                ProgressView()
            }
        } else if let message = error ?? location.error {
            stateCard(icon: "wifi.exclamationmark", title: "Let's try that again", message: message) {
                Button("Try again") {
                    location.error = nil
                    Task { await search(near: lastCoordinates, cityOverride: lastCity) }
                }
                .buttonStyle(.bordered)
            }
        } else if searched {
            if let notice {
                Label(notice, systemImage: "info.circle")
                    .font(.subheadline)
                    .foregroundStyle(.secondary)
            }
            HStack(alignment: .firstTextBaseline) {
                Text(resultsTitle).font(.title2.bold())
                Spacer()
                Text("\(visibleEvents.count) shown").font(.caption).foregroundStyle(.secondary)
            }
            if visibleEvents.isEmpty {
                stateCard(icon: "calendar.badge.magnifyingglass", title: "No plans found just yet",
                          message: events.isEmpty
                            ? "Try another city or widen your nearby search. More events appear as communities publish them."
                            : "Try Anytime or clear the event-name filter to see more of these results.") {
                    if !events.isEmpty {
                        Button("Clear filters") { dateFilter = .anytime; nameQuery = "" }
                            .buttonStyle(.bordered)
                    }
                }
            } else {
                LazyVGrid(columns: [GridItem(.adaptive(minimum: 280), alignment: .top)], spacing: 16) {
                    ForEach(visibleEvents) { event in
                        Button { selectedEvent = event } label: { eventCard(event) }
                            .buttonStyle(.plain)
                    }
                }
            }
        }
    }

    private func eventCard(_ event: DirectoryEvent) -> some View {
        VStack(alignment: .leading, spacing: 16) {
            HStack(alignment: .top) {
                VStack(spacing: 2) {
                    if event.startDate != nil {
                        Text(dateBadge(event, format: "MMM"))
                            .font(.caption.weight(.bold))
                        Text(dateBadge(event, format: "d"))
                            .font(.title.bold())
                    } else {
                        Image(systemName: "calendar").font(.title)
                    }
                }
                .padding(12)
                .background(palette.page, in: RoundedRectangle(cornerRadius: 14))
                Spacer()
                if let distance = event.distance_km {
                    Label(DiscoverDistance.display(kilometers: distance, locale: locale),
                          systemImage: "location")
                        .font(.caption)
                        .foregroundStyle(.secondary)
                }
            }
            Text(event.name).font(.title3.bold()).fixedSize(horizontal: false, vertical: true)
            Label(eventDate(event), systemImage: "clock")
                .font(.subheadline)
            Label(event.place, systemImage: "mappin.and.ellipse")
                .font(.subheadline).foregroundStyle(.secondary)
            Divider()
            HStack {
                Text(event.source).font(.caption).foregroundStyle(.secondary)
                Spacer()
                Label("Details", systemImage: "arrow.up.right").font(.subheadline.weight(.semibold))
            }
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .padding(20)
        .background(palette.surface, in: RoundedRectangle(cornerRadius: 22))
        .overlay(RoundedRectangle(cornerRadius: 22).stroke(palette.ink.opacity(0.08)))
        .accessibilityElement(children: .combine)
        .accessibilityHint("Opens event preview")
    }

    private func eventDate(_ event: DirectoryEvent, detailed: Bool = false) -> String {
        guard let date = event.startDate else { return "Check the event page for the time" }
        let formatter = DateFormatter()
        formatter.timeZone = event.calendar.timeZone
        formatter.dateStyle = detailed ? .full : .medium
        formatter.timeStyle = .short
        return "\(formatter.string(from: date)) (\(formatter.timeZone.abbreviation(for: date) ?? event.calendar.timeZone.identifier))"
    }

    private func dateBadge(_ event: DirectoryEvent, format: String) -> String {
        guard let date = event.startDate else { return "" }
        let formatter = DateFormatter()
        formatter.timeZone = event.calendar.timeZone
        formatter.dateFormat = format
        return formatter.string(from: date)
    }

    private func stateCard<Actions: View>(icon: String, title: String, message: String,
                                         @ViewBuilder actions: () -> Actions) -> some View {
        VStack(alignment: .leading, spacing: 14) {
            Image(systemName: icon).font(.largeTitle).foregroundStyle(.secondary)
                .accessibilityHidden(true)
            Text(title).font(.title3.bold())
            Text(message).foregroundStyle(.secondary).fixedSize(horizontal: false, vertical: true)
            actions()
        }
        .padding(24)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(palette.surface, in: RoundedRectangle(cornerRadius: 20))
    }

    private func distanceLabel(_ value: Int) -> String {
        DiscoverDistance.display(kilometers: DiscoverDistance.kilometers(Double(value), locale: locale),
                                 locale: locale)
    }

    @MainActor private func search(near coordinates: CLLocationCoordinate2D?, cityOverride: String? = nil) async {
        guard !loading else { return }
        let trimmedCity = (cityOverride ?? city).trimmingCharacters(in: .whitespacesAndNewlines)
        guard var components = URLComponents(url: directoryURL, resolvingAgainstBaseURL: false) else {
            error = "Unable to create the search URL."
            return
        }
        if let coordinates {
            components.queryItems = [
                URLQueryItem(name: "lat", value: String(coordinates.latitude)),
                URLQueryItem(name: "lon", value: String(coordinates.longitude)),
                URLQueryItem(name: "radius_km",
                             value: String(DiscoverDistance.kilometers(Double(radius), locale: locale)))
            ]
        } else {
            components.queryItems = [URLQueryItem(name: "city", value: trimmedCity)]
        }
        guard let url = components.url else {
            error = "Unable to create the search URL."
            return
        }
        loading = true
        location.error = nil
        lastCoordinates = coordinates
        lastCity = trimmedCity
        resultsTitle = coordinates != nil ? "Within \(distanceLabel(radius)) of you" :
            (trimmedCity.isEmpty ? "Upcoming events" : "Events in \(trimmedCity)")
        searched = false
        error = nil
        notice = nil
        events = []
        defer { loading = false }
        do {
            let (data, response) = try await session.data(from: url)
            guard let http = response as? HTTPURLResponse, http.statusCode == 200 else {
                throw URLError(.badServerResponse)
            }
            let result = try JSONDecoder().decode(DirectoryResponse.self, from: data)
            events = result.data.filter {
                $0.url.scheme?.lowercased() == "https" && $0.url.host != nil && $0.url.user == nil
            }.sorted { ($0.startDate ?? .distantFuture) < ($1.startDate ?? .distantFuture) }
            searched = true
            if result.meta.sources == 0 {
                notice = "This directory isn't listing any communities yet. Check back soon."
            } else if result.meta.unavailable_sources > 0 || result.meta.truncated {
                var messages: [String] = []
                if result.meta.unavailable_sources > 0 {
                    messages.append("Some communities couldn't be reached. You're seeing the events available right now.")
                }
                if result.meta.truncated {
                    messages.append("Showing the first 100 matches. Search a city or reduce your radius to narrow the results.")
                }
                notice = messages.joined(separator: " ")
            }
        } catch {
            self.error = "We couldn't reach the Planify event directory. Check your connection and try again. \(error.localizedDescription)"
        }
    }
}
