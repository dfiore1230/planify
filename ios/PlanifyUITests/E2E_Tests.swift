import XCTest

final class E2E_Tests: XCTestCase {
    var app: XCUIApplication!

    override func setUpWithError() throws {
        continueAfterFailure = false
        app = XCUIApplication()
        app.launchArguments += ["--uitesting"]
        app.launchEnvironment["UITEST_ACCOUNT"] = "manager"
    }

    func testAppearanceChoicesPersistAcrossLaunches() {
        app.launch()
        let settings = app.buttons["Settings"]
        XCTAssertTrue(settings.waitForExistence(timeout: 10))
        settings.tap()

        let preset = app.buttons["appearance-preset"]
        for _ in 0..<5 {
            if preset.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(preset.isHittable)
        preset.tap()
        app.buttons["Midnight"].tap()
        let editorial = app.segmentedControls.buttons["Editorial"]
        XCTAssertTrue(editorial.isHittable)
        editorial.tap()
        XCTAssertTrue(editorial.isSelected)

        app.terminate()
        app.launch()
        app.buttons["Settings"].tap()
        for _ in 0..<5 {
            if preset.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(preset.label.contains("Midnight"))
        XCTAssertTrue(editorial.isSelected)

        preset.tap()
        app.buttons["Default"].tap()
        app.segmentedControls.buttons["Compact"].tap()
    }

    func testScannerNavigationHidesManagementTabs() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "scanner"
        app.launch()

        XCTAssertTrue(app.buttons["Events"].waitForExistence(timeout: 10))
        XCTAssertTrue(app.staticTexts["No events yet"].waitForExistence(timeout: 10))
        XCTAssertFalse(app.buttons["Venues"].exists)
        XCTAssertFalse(app.buttons["Tickets"].exists)
        XCTAssertTrue(app.buttons["Settings"].exists)
        XCTAssertFalse(app.buttons["Create event"].exists)
    }

    func testDiscoverOffersManualSearchToScanner() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "scanner"
        app.launch()

        let discover = app.tabBars.buttons["Discover"]
        XCTAssertTrue(discover.waitForExistence(timeout: 10))
        discover.tap()
        XCTAssertTrue(app.textFields["City"].waitForExistence(timeout: 10))
        XCTAssertTrue(app.buttons["Search by city"].exists)
        XCTAssertTrue(app.buttons["Use my location"].exists)
        XCTAssertFalse(app.tabBars.buttons["Venues"].exists)
    }

    func testAnonymousLaunchShowsDiscoverAndServerSettings() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "anonymous"
        app.launch()

        XCTAssertTrue(app.textFields["City"].waitForExistence(timeout: 10))
        XCTAssertFalse(app.tabBars.buttons["Venues"].exists)
        XCTAssertFalse(app.tabBars.buttons["Events"].exists)
        app.tabBars.buttons["Settings"].tap()
        XCTAssertTrue(app.buttons["Add Server"].waitForExistence(timeout: 10))
    }

    func testDiscoverPreviewsEventsAndShowsPartialResults() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "anonymous"
        app.launchArguments += ["-discoveryDirectoryURL", "https://directory.example.com"]
        app.launch()

        let event = app.staticTexts["Jazz in the Garden"]
        for _ in 0..<4 {
            if event.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(event.waitForExistence(timeout: 10))
        XCTAssertTrue(app.staticTexts["Some communities couldn't be reached. You're seeing the events available right now."].exists)
        event.tap()
        XCTAssertTrue(app.navigationBars["Event preview"].waitForExistence(timeout: 5))
        XCTAssertTrue(app.staticTexts["Albany, NY"].exists)
        XCTAssertTrue(app.buttons["Done"].exists)
    }

    func testDiscoverUsesPlanifyDirectoryInsteadOfSavedAddress() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "anonymous"
        app.launchArguments += ["-discoveryDirectoryURL", "https://directory.example.com"]
        app.launch()
        XCTAssertTrue(app.staticTexts["Jazz in the Garden"].waitForExistence(timeout: 10))
        XCTAssertFalse(app.buttons["DiscoverySettings"].exists)
    }

    func testDiscoverEmptyResultsOfferGuidance() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "anonymous"
        app.launchEnvironment["UITEST_DISCOVERY"] = "empty"
        app.launchArguments += ["-discoveryDirectoryURL", "https://directory.example.com"]
        app.launch()
        let empty = app.staticTexts["No plans found just yet"]
        for _ in 0..<4 {
            if empty.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(empty.waitForExistence(timeout: 10))
    }

    func testDiscoverFailedSearchOffersRetry() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "anonymous"
        app.launchEnvironment["UITEST_DISCOVERY"] = "error"
        app.launchArguments += ["-discoveryDirectoryURL", "https://directory.example.com"]
        app.launch()
        let retry = app.buttons["Try again"]
        for _ in 0..<4 {
            if retry.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(retry.waitForExistence(timeout: 10))
    }

    func testDiscoverNameFilterCanBeClearedAtLargeTextSize() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "anonymous"
        app.launchArguments += [
            "-discoveryDirectoryURL", "https://directory.example.com",
            "-UIPreferredContentSizeCategoryName", "UICTContentSizeCategoryAccessibilityXXXL"
        ]
        app.launch()
        let filter = app.textFields["Filter results by event name"]
        for _ in 0..<8 {
            if filter.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(filter.waitForExistence(timeout: 10))
        filter.tap()
        filter.typeText("No matching title")
        app.swipeUp()
        let clear = app.buttons["Clear filters"]
        for _ in 0..<8 {
            if clear.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(clear.isHittable)
        clear.tap()
        let event = app.staticTexts["Jazz in the Garden"]
        for _ in 0..<8 {
            if event.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(event.exists)
    }

    func testViewerCanBrowseButCannotScanOrManage() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "viewer"
        app.launch()

        let tickets = app.buttons["Tickets"]
        XCTAssertTrue(tickets.waitForExistence(timeout: 10))
        let venues = app.buttons["Venues"]
        XCTAssertTrue(venues.exists)
        venues.tap()
        XCTAssertTrue(app.staticTexts["No venues yet"].waitForExistence(timeout: 10))
        XCTAssertFalse(app.buttons["AddVenueButton"].exists)
        tickets.tap()
        XCTAssertTrue(app.staticTexts["No tickets found"].waitForExistence(timeout: 10))
        XCTAssertFalse(app.buttons["TicketsScanButton"].exists)
    }

    func testManagerCanAddVenue() {
        app.launch()

        let venues = app.buttons["Venues"]
        XCTAssertTrue(venues.waitForExistence(timeout: 10))
        venues.tap()
        XCTAssertTrue(app.buttons["AddVenueButton"].waitForExistence(timeout: 10))
        XCTAssertTrue(app.buttons["AddVenueButton"].isEnabled)
    }

    func testEditorialNextEventOpensEventDetails() {
        app.launchEnvironment["UITEST_EVENT"] = "1"
        app.launch()

        let settings = app.buttons["Settings"]
        XCTAssertTrue(settings.waitForExistence(timeout: 10))
        settings.tap()
        let editorial = app.segmentedControls.buttons["Editorial"]
        for _ in 0..<5 {
            if editorial.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(editorial.isHittable)
        editorial.tap()
        app.buttons["Events"].tap()
        let next = app.descendants(matching: .any)["NextEvent"]
        XCTAssertTrue(next.waitForExistence(timeout: 10))
        next.tap()
        XCTAssertTrue(app.buttons["ScanTicketButton"].waitForExistence(timeout: 10))

        settings.tap()
        let compact = app.segmentedControls.buttons["Compact"]
        for _ in 0..<5 {
            if compact.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(compact.isHittable)
        compact.tap()
    }

    func testTodayHomeOpensEventsAndReturns() {
        app.launchEnvironment["UITEST_EVENT"] = "1"
        app.launch()

        let settings = app.buttons["Settings"]
        XCTAssertTrue(settings.waitForExistence(timeout: 10))
        settings.tap()
        let startScreen = app.segmentedControls["StartScreenPicker"]
        for _ in 0..<5 {
            if startScreen.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(startScreen.isHittable)
        startScreen.buttons["Today"].tap()
        app.tabBars.buttons["Today"].tap()
        XCTAssertTrue(app.descendants(matching: .any)["TodayNextEvent"].waitForExistence(timeout: 10))
        app.buttons["ShowAllEvents"].tap()
        let back = app.buttons["ReturnToToday"]
        XCTAssertTrue(back.waitForExistence(timeout: 10))
        back.tap()
        let next = app.descendants(matching: .any)["TodayNextEvent"]
        XCTAssertTrue(next.waitForExistence(timeout: 10))
        next.tap()
        XCTAssertTrue(app.buttons["ScanTicketButton"].waitForExistence(timeout: 10))

        settings.tap()
        for _ in 0..<5 {
            if startScreen.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(startScreen.isHittable)
        startScreen.buttons["Events"].tap()
    }

    func testTodayEmptyStateRespectsScannerPermissions() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "scanner"
        app.launch()

        let settings = app.buttons["Settings"]
        XCTAssertTrue(settings.waitForExistence(timeout: 10))
        settings.tap()
        let startScreen = app.segmentedControls["StartScreenPicker"]
        for _ in 0..<5 {
            if startScreen.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(startScreen.isHittable)
        startScreen.buttons["Today"].tap()
        app.tabBars.buttons["Today"].tap()
        XCTAssertTrue(app.staticTexts["No events yet"].waitForExistence(timeout: 10))
        XCTAssertTrue(app.buttons["ShowAllEvents"].exists)
        XCTAssertFalse(app.buttons["Create event"].exists)
        XCTAssertFalse(app.buttons["Tickets"].exists)

        settings.tap()
        for _ in 0..<5 {
            if startScreen.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(startScreen.isHittable)
        startScreen.buttons["Events"].tap()
    }

    func testScanActionUsesEventPermissionWithoutTicketTypes() {
        app.launchEnvironment["UITEST_EVENT"] = "1"
        app.launch()

        let event = app.staticTexts["A Night Together"]
        XCTAssertTrue(event.waitForExistence(timeout: 10))
        event.tap()
        XCTAssertTrue(app.buttons["ScanTicketButton"].waitForExistence(timeout: 10))
    }

    func testEventWithoutScanPermissionDoesNotOfferScanning() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "viewer"
        app.launchEnvironment["UITEST_EVENT"] = "1"
        app.launch()

        let event = app.staticTexts["A Night Together"]
        XCTAssertTrue(event.waitForExistence(timeout: 10))
        event.tap()
        XCTAssertFalse(app.buttons["ScanTicketButton"].exists)
    }

    func testUnconfirmedEventScanRemainsVisibleUntilDismissed() {
        app.launchEnvironment["UITEST_EVENT"] = "1"
        app.launchEnvironment["UITEST_SCAN_CODE"] = "UITEST_2XX_MALFORMED"
        app.launch()

        let event = app.staticTexts["A Night Together"]
        XCTAssertTrue(event.waitForExistence(timeout: 10))
        event.tap()
        let scan = app.buttons["ScanTicketButton"]
        XCTAssertTrue(scan.waitForExistence(timeout: 10))
        scan.tap()
        let inject = app.buttons["UITestInjectScanButton"]
        XCTAssertTrue(inject.waitForExistence(timeout: 10))
        inject.tap()
        XCTAssertTrue(app.staticTexts["Admission not confirmed"].waitForExistence(timeout: 10))
        XCTAssertTrue(app.staticTexts["Unable to confirm scan. Check admission before retrying."].exists)
        let done = app.buttons["Done"]
        XCTAssertTrue(done.exists)
        done.tap()
        XCTAssertFalse(app.staticTexts["Admission not confirmed"].exists)
    }

    func testPermissionFailureHidesRestrictedTabsAndOffersRetry() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "unavailable"
        app.launch()

        XCTAssertTrue(app.buttons["Retry"].waitForExistence(timeout: 10))
        XCTAssertFalse(app.buttons["Tickets"].exists)
        XCTAssertFalse(app.buttons["Venues"].exists)
        XCTAssertTrue(app.buttons["Settings"].exists)
        app.buttons["Retry"].tap()
        XCTAssertTrue(app.buttons["Retry"].waitForExistence(timeout: 10))
    }

    func testTabletNavigationUsesRoleScopedSidebar() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "manager"
        XCUIDevice.shared.orientation = .landscapeLeft
        app.launch()

        let events = app.descendants(matching: .any)["TabletEventsNavigation"]
        XCTAssertTrue(events.waitForExistence(timeout: 10))
        XCTAssertTrue(app.descendants(matching: .any)["TabletVenuesNavigation"].exists)
        XCTAssertTrue(app.descendants(matching: .any)["TabletTicketsNavigation"].exists)
        XCTAssertTrue(app.descendants(matching: .any)["TabletReportsNavigation"].exists)
        XCTAssertTrue(app.descendants(matching: .any)["TabletSettingsNavigation"].exists)
        XCTAssertTrue(app.descendants(matching: .any)["EventsEmptyState"].waitForExistence(timeout: 10))
    }

    func testTabletSidebarHidesManagementDestinationsForScanner() {
        app.launchEnvironment["UITEST_ACCOUNT"] = "scanner"
        XCUIDevice.shared.orientation = .portrait
        app.launch()

        let showSidebar = app.buttons["ToggleSidebar"]
        XCTAssertTrue(showSidebar.waitForExistence(timeout: 10))
        showSidebar.tap()
        XCTAssertTrue(app.descendants(matching: .any)["TabletEventsNavigation"].waitForExistence(timeout: 10))
        XCTAssertFalse(app.descendants(matching: .any)["TabletVenuesNavigation"].exists)
        XCTAssertFalse(app.descendants(matching: .any)["TabletTicketsNavigation"].exists)
        XCTAssertFalse(app.descendants(matching: .any)["TabletReportsNavigation"].exists)
        XCTAssertTrue(app.descendants(matching: .any)["TabletSettingsNavigation"].exists)
    }

    func testScanTicketFromTicketsList() throws {
        throw XCTSkip("Requires a configured server instance")
        let testCode = try XCTUnwrap(ProcessInfo.processInfo.environment["PLANIFY_UI_TEST_TICKET_CODE"])
        app.launchEnvironment["UITEST_SCAN_CODE"] = testCode
        app.launch()

        // Tap Tickets tab (tab bar label might be accessible as a button)
        let ticketsButton = app.buttons["Tickets"]
        XCTAssertTrue(ticketsButton.waitForExistence(timeout: 5))
        ticketsButton.tap()

        // Tap scan toolbar button
        let scanButton = app.buttons["TicketsScanButton"]
        XCTAssertTrue(scanButton.waitForExistence(timeout: 5))
        scanButton.tap()

        // Wait for scanner to appear and inject scan via hidden button
        let injectButton = app.buttons["UITestInjectScanButton"]
        XCTAssertTrue(injectButton.waitForExistence(timeout: 5))
        injectButton.tap()

        // Wait for toast indicating success or failure (use accessibility id)
        let toastButton = app.buttons["ScanToast"]
        XCTAssertTrue(toastButton.waitForExistence(timeout: 6), "Expected a scan result toast to appear")
        // Dismiss the toast
        toastButton.tap()

        // Ensure ticket list refreshes and shows the ticket as used (expecting 'Used' somewhere)
        let usedPredicate = NSPredicate(format: "label CONTAINS[c] 'used'")
        let usedElement = app.staticTexts.containing(usedPredicate).element
        XCTAssertTrue(usedElement.waitForExistence(timeout: 8), "Expected ticket to show as used after scan")
    }

    func testScanTicketNotFound404() throws {
        // Use a deterministic UITest-only code to simulate server 404
        let testCode = "UITEST_404_NOTFOUND"
        app.launchEnvironment["UITEST_SCAN_CODE"] = testCode
        app.launch()

        // Navigate to Tickets
        let ticketsButton = app.buttons["Tickets"]
        XCTAssertTrue(ticketsButton.waitForExistence(timeout: 5))
        ticketsButton.tap()

        // Tap scan toolbar button
        let scanButton = app.buttons["TicketsScanButton"]
        XCTAssertTrue(scanButton.waitForExistence(timeout: 5))
        scanButton.tap()

        // Inject the test scan
        let injectButton = app.buttons["UITestInjectScanButton"]
        XCTAssertTrue(injectButton.waitForExistence(timeout: 5))
        injectButton.tap()

        // Expect a toast containing 'Ticket not found' (case-insensitive)
        let toastButton = app.buttons["ScanToast"]
        XCTAssertTrue(toastButton.waitForExistence(timeout: 6), "Expected a scan result toast to appear")
        XCTAssertTrue(toastButton.label.lowercased().contains("ticket not found"), "Expected toast to contain 'Ticket not found' for 404 response")

        // Dismiss the toast
        toastButton.tap()
    }

    func testScanTicketUnauthorized401() throws {
        // Simulates the client's unauthorized error, not a live server response.
        let testCode = "UITEST_401_UNAUTHORIZED"
        app.launchEnvironment["UITEST_SCAN_CODE"] = testCode
        app.launch()

        // Navigate to Tickets
        let ticketsButton = app.buttons["Tickets"]
        XCTAssertTrue(ticketsButton.waitForExistence(timeout: 5))
        ticketsButton.tap()

        // Tap scan toolbar button
        let scanButton = app.buttons["TicketsScanButton"]
        XCTAssertTrue(scanButton.waitForExistence(timeout: 5))
        scanButton.tap()

        // Inject the test scan
        let injectButton = app.buttons["UITestInjectScanButton"]
        XCTAssertTrue(injectButton.waitForExistence(timeout: 5))
        injectButton.tap()

        let toastButton = app.buttons["ScanToast"]
        XCTAssertTrue(toastButton.waitForExistence(timeout: 6), "Expected a scan result toast to appear")
        XCTAssertTrue(toastButton.label.contains("Unauthorized. Check API key."), "Expected the authorization error in the scan toast")

        // Dismiss the toast
        toastButton.tap()
    }

    func testScanTicketMalformed2xx() throws {
        // Use a deterministic UITest-only code to simulate a 2xx success with malformed payload
        let testCode = "UITEST_2XX_MALFORMED_EXAMPLE"
        app.launchEnvironment["UITEST_SCAN_CODE"] = testCode
        app.launch()

        // Navigate to Tickets
        let ticketsButton = app.buttons["Tickets"]
        XCTAssertTrue(ticketsButton.waitForExistence(timeout: 5))
        ticketsButton.tap()

        // Tap scan toolbar button
        let scanButton = app.buttons["TicketsScanButton"]
        XCTAssertTrue(scanButton.waitForExistence(timeout: 5))
        scanButton.tap()

        // Inject the test scan
        let injectButton = app.buttons["UITestInjectScanButton"]
        XCTAssertTrue(injectButton.waitForExistence(timeout: 5))
        injectButton.tap()

        // Expect a toast indicating a generic scanned message and no raw JSON exposure
        let toastButton = app.buttons["ScanToast"]
        XCTAssertTrue(toastButton.waitForExistence(timeout: 6), "Expected a scan result toast to appear")
        let label = toastButton.label.lowercased()
        XCTAssertTrue(label.contains("unable") || label.contains("confirm") || label.contains("ticket"), "Expected an unconfirmed scan message")
        XCTAssertFalse(label.contains("{") || label.contains("}"), "Toast should not display raw JSON body")

        // Dismiss the toast
        toastButton.tap()
    }

    func testCameraPermissionDenied() throws {
        // Simulate camera permission denial via launch env var
        app.launchEnvironment["UITEST_SIMULATE_CAMERA_DENIED"] = "1"
        app.launch()

        // Navigate to Tickets
        let ticketsButton = app.buttons["Tickets"]
        XCTAssertTrue(ticketsButton.waitForExistence(timeout: 5))
        ticketsButton.tap()

        // Tap scan toolbar button
        let scanButton = app.buttons["TicketsScanButton"]
        XCTAssertTrue(scanButton.waitForExistence(timeout: 5))
        scanButton.tap()

        // Expect an on-screen error containing 'Camera access denied' (case-insensitive)
        let errorPredicate = NSPredicate(format: "label CONTAINS[c] 'camera access denied'")
        let errorElement = app.staticTexts.containing(errorPredicate).element
        XCTAssertTrue(errorElement.waitForExistence(timeout: 6), "Expected a camera access denied message to appear")

        // Dismiss the scanner using the Cancel button
        let cancelButton = app.buttons["Cancel"]
        if cancelButton.waitForExistence(timeout: 3) { cancelButton.tap() }
    }

    func testMediaLibraryDisplaysAllItems() throws {
        throw XCTSkip("Requires a configured server instance")
        app.launch()
        let eventsButton = app.buttons["Events"]
        XCTAssertTrue(eventsButton.waitForExistence(timeout: 5))
        eventsButton.tap()

        // Open any event, then open edit -> Media Library (this depends on UI structure)
        // For robust test, search for a button that opens media library
        let mediaButton = app.buttons["Media Library"]
        if mediaButton.waitForExistence(timeout: 5) {
            mediaButton.tap()
            // Wait for collection to load
            let firstThumbnail = app.images.firstMatch
            XCTAssertTrue(firstThumbnail.waitForExistence(timeout: 10))

            // Tap debug log button to assert it's present and doesn't crash
            let debugButton = app.buttons["MediaDebugLogButton"]
            if debugButton.waitForExistence(timeout: 3) {
                debugButton.tap()
            }
        } else {
            XCTFail("Media Library entry point not found")
        }
    }

    func testOnboardingControlsHaveAccessibilityIdentifiers() throws {
        throw XCTSkip("Requires a clean onboarding state")
        app.launch()

        XCTAssertTrue(app.textFields["ServerURLField"].waitForExistence(timeout: 5))
        XCTAssertTrue(app.secureTextFields["ServerAPIKeyField"].waitForExistence(timeout: 5))
        XCTAssertTrue(app.buttons["ConnectServerButton"].waitForExistence(timeout: 5))
    }

    func testOnboardingLabelsAreVoiceOverFriendly() throws {
        throw XCTSkip("Requires a clean onboarding state")
        app.launch()

        let title = app.staticTexts["Add an Planify Instance"]
        XCTAssertTrue(title.waitForExistence(timeout: 5))
        XCTAssertFalse(title.label.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty)
    }
}
