import SwiftUI

struct EventDetailView: View {
    @Environment(\.dismiss) private var dismiss
    @EnvironmentObject private var appSettings: AppSettings

    @State private var event: Event
    @State private var isEditing: Bool = false
    @State private var isPerformingAction: Bool = false
    @State private var actionError: String?
    @State private var showingDeleteConfirm: Bool = false
    @State private var showingCloneConfirm: Bool = false
    @State private var showingScanner: Bool = false
    @State private var isProcessingScan: Bool = false
    @State private var scanToastMessage: String?
    @State private var showingScanToast: Bool = false
    @State private var scanResultTitle = ""

    private let repository: EventRepository
    private let checkInRepository: CheckInRepositoryProtocol
    private let instance: InstanceProfile
    private let onSave: ((Event) -> Void)?
    private let onDelete: ((Event) -> Void)?

    init(
        event: Event,
        repository: EventRepository,
        checkInRepository: CheckInRepositoryProtocol,
        instance: InstanceProfile,
        onSave: ((Event) -> Void)? = nil,
        onDelete: ((Event) -> Void)? = nil
    ) {
        self.repository = repository
        self.checkInRepository = checkInRepository
        self.instance = instance
        self.onSave = onSave
        self.onDelete = onDelete
        _event = State(initialValue: event)
    }
    
    private func makeAbsoluteURL(_ urlString: String?) -> URL? {
        guard let urlString = urlString, !urlString.isEmpty else { return nil }
        
        // If already absolute, return as-is
        if urlString.hasPrefix("http://") || urlString.hasPrefix("https://") {
            return URL(string: urlString)
        }
        
        // Convert relative URL to absolute
        var baseURLString = instance.baseURL.absoluteString
        if baseURLString.hasSuffix("/api") {
            baseURLString = String(baseURLString.dropLast(4))
        }
        if baseURLString.hasSuffix("/") {
            baseURLString = String(baseURLString.dropLast())
        }
        let path = urlString.hasPrefix("/") ? urlString : "/" + urlString
        return URL(string: baseURLString + path)
    }

    var body: some View {
        Form {
            Section {
                if let url = makeAbsoluteURL(event.flyerImageUrl) {
                    AsyncImage(url: url) { image in
                        image
                            .resizable()
                            .aspectRatio(contentMode: .fit)
                    } placeholder: {
                        ProgressView()
                    }
                    .frame(maxWidth: .infinity, maxHeight: 300)
                    .clipShape(RoundedRectangle(cornerRadius: 12))
                    .accessibilityHidden(true)
                }
                Text(event.name)
                    .font(.system(.title, design: .serif))
                    .accessibilityAddTraits(.isHeader)
                Label(event.formattedDateTime(event.startAt), systemImage: "calendar")
                    .foregroundColor(.secondary)
                Label(event.venueDisplayDescription, systemImage: "mappin")
                    .foregroundColor(.secondary)
                if let description = event.description, !description.isEmpty {
                    Text(description)
                }
                if let category = event.category, !category.isEmpty {
                    Label(category, systemImage: "tag")
                        .foregroundColor(.secondary)
                }
                if let group = event.groupSlug, !group.isEmpty {
                    Label("Pick list: \(group)", systemImage: "list.bullet")
                        .foregroundColor(.secondary)
                }
            }

            if event.canScan {
                Section {
                    if isProcessingScan {
                        ProgressView("Confirming ticket...")
                    }
                    Button {
                        showingScanner = true
                    } label: {
                        Label("Scan Ticket", systemImage: "qrcode.viewfinder")
                    }
                    .accessibilityIdentifier("ScanTicketButton")
                    .disabled(isProcessingScan)
                }
            }

            Section(header: Text("Communication")) {
                NavigationLink {
                    EventChatView(eventId: event.id, instance: instance)
                } label: {
                    Label("Event Chat", systemImage: "message")
                }
            }

            Section(header: Text("When")) {
                HStack {
                    Label("Starts", systemImage: "clock")
                    Spacer()
                    Text(event.formattedDateTime(event.startAt))
                }
                HStack {
                    Label("Ends", systemImage: "clock.fill")
                    Spacer()
                    Text(event.formattedDateTime(event.endAt))
                }
                if event.endAt > event.startAt {
                    let minutes = Int(event.endAt.timeIntervalSince(event.startAt) / 60)
                    HStack {
                        Label("Duration", systemImage: "timer")
                        Spacer()
                        Text("\(minutes) minutes")
                            .foregroundColor(.secondary)
                    }
                }
            }

            Section(header: Text("Location")) {
                HStack {
                    Label("Venue", systemImage: "building.2")
                    Spacer()
                    Text(event.venueDisplayDescription)
                        .foregroundColor(.secondary)
                }
                if let roomId = event.roomId {
                    HStack {
                        Label("Room", systemImage: "door.left.hand.open")
                        Spacer()
                        Text(roomId)
                            .foregroundColor(.secondary)
                    }
                }
            }

            if event.isRecurring == true {
                Section(header: Text("Recurrence")) {
                    Label("Repeats", systemImage: "arrow.triangle.2.circlepath")
                        .foregroundColor(.secondary)
                }
            }

            Section(header: Text("Attendance")) {
                if let capacity = event.capacity {
                    HStack {
                        Label("Capacity", systemImage: "person.3")
                        Spacer()
                        Text(String(capacity))
                            .foregroundColor(.secondary)
                    }
                }
                Label(
                    (event.attendeesVisible ?? true) ? "Attendee list visible" : "Attendee list hidden",
                    systemImage: (event.attendeesVisible ?? true) ? "eye" : "eye.slash"
                )
                .foregroundColor(.secondary)
            }
            
            if !event.ticketTypes.isEmpty {
                Section(header: Text("Tickets")) {
                    ForEach(event.ticketTypes) { ticket in
                        HStack {
                            Text(ticket.name)
                            Spacer()
                            if let price = ticket.price, let currency = ticket.currency {
                                let display = "\(currency) \(price)"
                                Text(verbatim: display)
                                    .foregroundColor(.secondary)
                            } else {
                                Text("Free")
                                    .foregroundColor(.secondary)
                            }
                        }
                    }
                }
            }

            Section(header: Text("Quick actions")) {
                if event.canClone {
                    Button {
                        showingCloneConfirm = true
                    } label: {
                        Label("Clone event", systemImage: "doc.on.doc")
                    }
                    .accessibilityIdentifier("CloneEventButton")
                    .disabled(isPerformingAction)
                    .alert("Clone Event", isPresented: $showingCloneConfirm) {
                        Button("Clone") { Task { await cloneEvent() } }
                        Button("Cancel", role: .cancel) { }
                    } message: {
                        Text("Create a draft copy of this event. Sales, attendees, and check-ins will not be copied.")
                    }
                }

                if event.canDelete {
                    Button(role: .destructive) {
                        showingDeleteConfirm = true
                    } label: {
                        Label("Delete event", systemImage: "trash")
                    }
                    .accessibilityIdentifier("DeleteEventButton")
                    .disabled(isPerformingAction)
                    .alert("Delete Event", isPresented: $showingDeleteConfirm) {
                        Button("Delete", role: .destructive) { Task { await deleteEvent() } }
                        Button("Cancel", role: .cancel) { }
                    } message: {
                        Text("This action cannot be undone.")
                    }
                }

                if let actionError {
                    Text(actionError)
                        .font(.footnote)
                        .foregroundColor(.red)
                }
            }
        }
        .navigationTitle("Event")
        .toolbar {
            ToolbarItem(placement: .navigationBarTrailing) {
                if event.canEdit {
                    Button("Edit") {
                        isEditing = true
                    }
                    .accessibilityIdentifier("EditEventButton")
                }
            }
            ToolbarItem(placement: .navigationBarTrailing) {
                if let shareURL = event.onlineURL {
                    ShareLink(item: shareURL, subject: Text(event.name), message: Text(event.description ?? "")) {
                        Image(systemName: "square.and.arrow.up")
                    }
                }
            }
        }
        .sheet(isPresented: $isEditing) {
            NavigationStack {
                EventFormView(
                    event: event,
                    repository: repository,
                    instance: instance
                ) { updated in
                    self.event = updated
                    onSave?(updated)
                }
            }
        }
        .sheet(isPresented: $showingScanner) {
            QRScannerView { scannedCode in
                showingScanner = false
                Task {
                    await processScan(code: scannedCode)
                }
            }
        }
        .overlay(alignment: .bottom) {
            if showingScanToast, let message = scanToastMessage {
                VStack(alignment: .leading, spacing: 12) {
                    Text(scanResultTitle)
                        .font(.title2.bold())
                        .accessibilityAddTraits(.isHeader)
                    Text(message)
                        .font(.body)
                    HStack {
                        Button("Done") {
                            showingScanToast = false
                        }
                        Spacer()
                        Button("Scan another ticket") {
                            showingScanToast = false
                            showingScanner = true
                        }
                        .buttonStyle(.borderedProminent)
                    }
                }
                .frame(maxWidth: .infinity, alignment: .leading)
                .padding(20)
                .background(.regularMaterial)
                .clipShape(RoundedRectangle(cornerRadius: 16))
                .padding()
                .accessibilityIdentifier("ScanToast")
            }
        }
        .task { await refreshEventDetails() }
        .tint(.accentColor)
        // Debug overlay removed
    }
    
    private func processScan(code: String) async {
        guard !isProcessingScan else { return }
        isProcessingScan = true

        do {
            let result = try await checkInRepository.scanTicket(
                code: code,
                eventId: event.id,
                gateId: nil,
                deviceId: UIDevice.current.identifierForVendor?.uuidString,
                instance: instance
            )
            await MainActor.run {
                scanResultTitle = result.status == .unknown ? "Admission not confirmed" : result.status.displayName
                if result.status.isSuccess {
                    scanToastMessage = result.holder ?? result.message ?? "Ticket scanned successfully."
                } else {
                    scanToastMessage = result.message ?? "Check the ticket before continuing."
                }
                showingScanToast = true
                isProcessingScan = false
            }
        } catch is DecodingError {
            // Swift-level decoding errors (rare)
            await MainActor.run {
                scanResultTitle = "Admission not confirmed"
                scanToastMessage = "Invalid server response. Check admission before retrying."
                showingScanToast = true
                isProcessingScan = false
            }
        } catch let apiError as APIError {
            // Avoid showing that raw body to users; present a generic, user-friendly message instead.
            await MainActor.run {
                scanResultTitle = "Admission not confirmed"
                switch apiError {
                case .decodingError:
                    scanToastMessage = "Invalid server response. Check admission before retrying."
                default:
                    let errMsg = apiError.errorDescription ?? "An error occurred"
                    scanToastMessage = "\(errMsg) Check admission before retrying."
                }
                showingScanToast = true
                isProcessingScan = false
            }
        } catch {
            await MainActor.run {
                scanResultTitle = "Admission not confirmed"
                scanToastMessage = "\(error.localizedDescription) Check admission before retrying."
                showingScanToast = true
                isProcessingScan = false
            }
        }
    }

    private func cloneEvent() async {
        guard !isPerformingAction else { return }
        isPerformingAction = true
        actionError = nil
        do {
            let cloned = try await repository.cloneEvent(id: event.id, instance: instance)
            await MainActor.run {
                event = cloned
                onSave?(cloned)
                isPerformingAction = false
            }
        } catch {
            await MainActor.run {
                actionError = error.localizedDescription
                isPerformingAction = false
            }
        }
    }

    private func deleteEvent() async {
        guard !isPerformingAction else { return }
        isPerformingAction = true
        actionError = nil
        do {
            try await repository.deleteEvent(id: event.id, instance: instance)
            await MainActor.run {
                onDelete?(event)
                dismiss()
                isPerformingAction = false
            }
        } catch {
            await MainActor.run {
                actionError = error.localizedDescription
                isPerformingAction = false
            }
        }
    }

    private func archiveEvent() async {
        guard !isPerformingAction else { return }
        isPerformingAction = true
        actionError = nil
        struct ArchiveDTO: Encodable { let publish_state: String }
        do {
            let saved = try await repository.patchEvent(id: event.id, body: ArchiveDTO(publish_state: "archived"), instance: instance)
            await MainActor.run {
                event = saved
                onSave?(saved)
                isPerformingAction = false
            }
        } catch {
            await MainActor.run {
                actionError = error.localizedDescription
                isPerformingAction = false
            }
        }
    }

    private func refreshEventDetails() async {
        do {
            let latest = try await repository.getEvent(id: event.id, instance: instance)
            await MainActor.run {
                event = latest
            }
        } catch {
            // Keep showing the existing event; avoid surfacing error inline
        }
    }
}
