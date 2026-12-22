import XCTest
@testable import Planify

final class DiscoveryTests: XCTestCase {
    private func event(start: String, timezone: String = "America/New_York", source: String = "one.example") throws -> DirectoryEvent {
        let json = """
        {"id":"same-id","name":"Concert","starts_at":"\(start)","timezone":"\(timezone)",
        "city":"Albany","state":"NY","source":"\(source)","url":"https://\(source)/event"}
        """
        return try JSONDecoder().decode(DirectoryEvent.self, from: Data(json.utf8))
    }

    func testTodayUsesEventTimezoneAndParsesFractionalSeconds() throws {
        let now = try XCTUnwrap(ISO8601DateFormatter().date(from: "2026-12-22T01:00:00Z"))
        let tonight = try event(start: "2026-12-22T03:00:00.000Z")
        let tomorrow = try event(start: "2026-12-22T15:00:00Z")
        XCTAssertNotNil(tonight.startDate)
        XCTAssertTrue(DiscoverDateFilter.today.includes(tonight, now: now))
        XCTAssertFalse(DiscoverDateFilter.today.includes(tomorrow, now: now))
    }

    func testWeekendAndSevenDayFiltersRespectBoundaries() throws {
        let now = try XCTUnwrap(ISO8601DateFormatter().date(from: "2026-12-21T17:00:00Z"))
        XCTAssertTrue(DiscoverDateFilter.weekend.includes(try event(start: "2026-12-26T20:00:00Z"), now: now))
        XCTAssertFalse(DiscoverDateFilter.weekend.includes(try event(start: "2026-12-28T15:00:00Z"), now: now))
        XCTAssertTrue(DiscoverDateFilter.week.includes(try event(start: "2026-12-28T16:59:59Z"), now: now))
        XCTAssertFalse(DiscoverDateFilter.week.includes(try event(start: "2026-12-28T17:00:00Z"), now: now))
        XCTAssertFalse(DiscoverDateFilter.week.includes(try event(start: "2026-12-21T16:00:00Z"), now: now))
    }

    func testSourcesKeepIdenticalEventIDsDistinctAndMissingDatesRemainBrowsable() throws {
        let first = try event(start: "invalid")
        let second = try event(start: "invalid", source: "two.example")
        XCTAssertNotEqual(first.id, second.id)
        XCTAssertNil(first.startDate)
        XCTAssertTrue(DiscoverDateFilter.anytime.includes(first))
        XCTAssertFalse(DiscoverDateFilter.today.includes(first))
        XCTAssertEqual(first.place, "Albany, NY")
    }

    func testDistanceUsesLocaleAndConvertsSearchRadiusToKilometers() {
        let us = Locale(identifier: "en_US")
        let uk = Locale(identifier: "en_GB")
        let france = Locale(identifier: "fr_FR")
        XCTAssertEqual(DiscoverDistance.kilometers(50, locale: us), 80.4672, accuracy: 0.0001)
        XCTAssertEqual(DiscoverDistance.kilometers(50, locale: uk), 80.4672, accuracy: 0.0001)
        XCTAssertEqual(DiscoverDistance.kilometers(50, locale: france), 50, accuracy: 0.0001)
        XCTAssertTrue(DiscoverDistance.display(kilometers: 80.4672, locale: us).contains("mi"))
        XCTAssertTrue(DiscoverDistance.display(kilometers: 50, locale: france).contains("km"))
    }
}
