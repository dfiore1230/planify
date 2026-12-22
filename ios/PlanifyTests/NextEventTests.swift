import XCTest
@testable import Planify

@MainActor
final class NextEventTests: XCTestCase {
    private let now = Date(timeIntervalSince1970: 1_000)

    private func event(_ id: String, start: TimeInterval, end: TimeInterval, state: PublishState = .published) -> Event {
        Event(
            id: id,
            name: id,
            startAt: Date(timeIntervalSince1970: start),
            endAt: Date(timeIntervalSince1970: end),
            venueId: nil,
            publishState: state
        )
    }

    func testPrefersEarliestOngoingThenUpcomingEvent() {
        let events = [
            event("later", start: 1_500, end: 1_600),
            event("ongoing", start: 900, end: 1_100),
            event("next", start: 1_200, end: 1_300),
            event("past", start: 100, end: 1_000)
        ]
        XCTAssertEqual(EventsListViewModel.nextEvent(in: events, at: now)?.id, "ongoing")
        XCTAssertEqual(EventsListViewModel.nextEvent(in: events, at: Date(timeIntervalSince1970: 1_100))?.id, "next")
    }

    func testExcludesArchivedAndEndedEventsAndBreaksTiesByID() {
        let events = [
            event("archived", start: 1_001, end: 1_200, state: .archived),
            event("ended", start: 100, end: 1_000),
            event("b", start: 1_100, end: 1_200),
            event("a", start: 1_100, end: 1_200)
        ]
        XCTAssertEqual(EventsListViewModel.nextEvent(in: events, at: now)?.id, "a")
        XCTAssertNil(EventsListViewModel.nextEvent(in: Array(events.prefix(2)), at: now))
        XCTAssertNil(EventsListViewModel.nextEvent(in: [], at: now))
    }
}
