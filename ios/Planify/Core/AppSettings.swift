import Foundation
import SwiftUI
import Combine

enum AppearancePreset: String, CaseIterable, Identifiable {
    case standard, canvas, midnight, studio

    var id: String { rawValue }

    var title: String {
        switch self {
        case .standard: return "Default"
        case .canvas: return "Canvas"
        case .midnight: return "Midnight"
        case .studio: return "Studio"
        }
    }

    var colorScheme: ColorScheme? {
        switch self {
        case .standard: return nil
        case .canvas, .studio: return .light
        case .midnight: return .dark
        }
    }

    var page: Color {
        switch self {
        case .standard: return Color(UIColor.systemGroupedBackground)
        case .canvas: return Color(hex: "#EFEDE8") ?? .white
        case .midnight: return Color(hex: "#141A1A") ?? .black
        case .studio: return Color(hex: "#EDF0F3") ?? .white
        }
    }

    var surface: Color {
        switch self {
        case .standard: return .systemBackground
        case .canvas: return Color(hex: "#FAF9F5") ?? .white
        case .midnight: return Color(hex: "#1C2423") ?? .black
        case .studio: return .white
        }
    }

    var ink: Color {
        switch self {
        case .standard: return .primary
        case .canvas: return Color(hex: "#20231F") ?? .black
        case .midnight: return Color(hex: "#F0F3EA") ?? .white
        case .studio: return Color(hex: "#17212B") ?? .black
        }
    }
}

final class AppSettings: ObservableObject {
    static let shared = AppSettings()

    @Published var timeZoneIdentifier: String {
        didSet { persist() }
    }

    @Published var themeMode: String {
        didSet { persist() }
    }

    @Published var eventLayout: String {
        didSet { persist() }
    }

    @Published var startScreen: String {
        didSet { persist() }
    }

    @Published var appearancePreset: AppearancePreset {
        didSet { persist() }
    }

    var timeZone: TimeZone {
        TimeZone(identifier: timeZoneIdentifier) ?? .current
    }

    private let defaults: UserDefaults
    private let timeZoneKey = "app_settings.time_zone_identifier"
    private let themeModeKey = "app_settings.theme_mode"
    private let eventLayoutKey = "app_settings.event_layout"
    private let startScreenKey = "app_settings.start_screen"
    private let appearancePresetKey = "app_settings.appearance_preset"

    init(defaults: UserDefaults = .standard) {
        self.defaults = defaults
        if let stored = defaults.string(forKey: timeZoneKey), TimeZone(identifier: stored) != nil {
            timeZoneIdentifier = stored
        } else {
            timeZoneIdentifier = TimeZone.current.identifier
        }
        if let stored = defaults.string(forKey: themeModeKey),
           ["light", "dark", "system"].contains(stored) {
            themeMode = stored
        } else {
            themeMode = "system"
        }
        let layout = defaults.string(forKey: eventLayoutKey)
        eventLayout = layout == "editorial" ? "editorial" : "compact"
        startScreen = defaults.string(forKey: startScreenKey) == "today" ? "today" : "events"
        appearancePreset = AppearancePreset(rawValue: defaults.string(forKey: appearancePresetKey) ?? "") ?? .standard
    }

    func resetTimeZoneToCurrent() {
        timeZoneIdentifier = TimeZone.current.identifier
    }

    private func persist() {
        defaults.set(timeZoneIdentifier, forKey: timeZoneKey)
        defaults.set(themeMode, forKey: themeModeKey)
        defaults.set(eventLayout, forKey: eventLayoutKey)
        defaults.set(startScreen, forKey: startScreenKey)
        defaults.set(appearancePreset.rawValue, forKey: appearancePresetKey)
    }
}
