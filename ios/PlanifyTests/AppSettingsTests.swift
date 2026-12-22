import XCTest
@testable import Planify

final class AppSettingsTests: XCTestCase {
    @MainActor
    func testAppearancePresetsPersistWithoutChangingLayoutOrThemeMode() async {
        let suite = "AppSettingsTests.\(UUID().uuidString)"
        let defaults = UserDefaults(suiteName: suite)!
        defer { defaults.removePersistentDomain(forName: suite) }

        let settings = AppSettings(defaults: defaults)
        settings.themeMode = "system"
        settings.eventLayout = "editorial"
        for preset in AppearancePreset.allCases {
            settings.appearancePreset = preset
            let restored = AppSettings(defaults: defaults)
            XCTAssertEqual(restored.appearancePreset, preset)
            XCTAssertEqual(restored.eventLayout, "editorial")
            XCTAssertEqual(restored.themeMode, "system")
        }
        defaults.set("unknown", forKey: "app_settings.appearance_preset")
        XCTAssertEqual(AppSettings(defaults: defaults).appearancePreset, .standard)
    }

    @MainActor
    func testEventLayoutPersistsAndInvalidValueFallsBack() async {
        let suite = "AppSettingsTests.\(UUID().uuidString)"
        let defaults = UserDefaults(suiteName: suite)!
        defer { defaults.removePersistentDomain(forName: suite) }

        let settings = AppSettings(defaults: defaults)
        XCTAssertEqual(settings.eventLayout, "compact")
        settings.eventLayout = "editorial"
        XCTAssertEqual(AppSettings(defaults: defaults).eventLayout, "editorial")

        defaults.set("invalid", forKey: "app_settings.event_layout")
        XCTAssertEqual(AppSettings(defaults: defaults).eventLayout, "compact")
    }

    @MainActor
    func testStartScreenPersistsIndependentlyAndInvalidValueFallsBack() async {
        let suite = "AppSettingsTests.\(UUID().uuidString)"
        let defaults = UserDefaults(suiteName: suite)!
        defer { defaults.removePersistentDomain(forName: suite) }

        let settings = AppSettings(defaults: defaults)
        XCTAssertEqual(settings.startScreen, "events")
        settings.eventLayout = "editorial"
        settings.startScreen = "today"
        let restored = AppSettings(defaults: defaults)
        XCTAssertEqual(restored.startScreen, "today")
        XCTAssertEqual(restored.eventLayout, "editorial")

        defaults.set("invalid", forKey: "app_settings.start_screen")
        XCTAssertEqual(AppSettings(defaults: defaults).startScreen, "events")
    }
}
