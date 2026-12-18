import SwiftUI

struct EventChatView: View {
    let eventId: String
    let instance: InstanceProfile
    @EnvironmentObject private var instanceStore: InstanceStore
    @Environment(\.httpClient) private var httpClient

    @State private var messages: [EventChatMessage] = []
    @State private var latestId = 0
    @State private var draftBody = ""
    @State private var imageUrl = ""
    @State private var errorMessage: String?
    @State private var reportMessage: EventChatMessage?
    @State private var reportReason = ""
    @State private var pollTask: Task<Void, Never>?

    var body: some View {
        VStack(spacing: 0) {
            if let errorMessage {
                Text(errorMessage)
                    .foregroundColor(.red)
                    .font(.footnote)
                    .padding(8)
            }

            List {
                ForEach(messages) { message in
                    VStack(alignment: .leading, spacing: 6) {
                        Text(message.author.name ?? "User")
                            .font(.subheadline.weight(.semibold))
                        if let body = message.body, !body.isEmpty {
                            Text(body)
                        }
                        if let imageUrl = message.imageUrl,
                           let url = URL(string: imageUrl) {
                            AsyncImage(url: url) { phase in
                                switch phase {
                                case .empty:
                                    ProgressView()
                                case .success(let image):
                                    image.resizable().scaledToFit()
                                case .failure:
                                    Text("Image could not be loaded.").font(.caption)
                                @unknown default:
                                    Text("Image could not be loaded.").font(.caption)
                                }
                            }
                            .frame(maxHeight: 240)
                            .cornerRadius(8)
                            .accessibilityLabel("Chat attachment")
                        }
                        HStack {
                            Button("Report") { reportMessage = message }
                            if message.canDelete {
                                Button("Delete", role: .destructive) {
                                    Task { await delete(message) }
                                }
                            }
                        }
                        .font(.caption)
                    }
                    .padding(.vertical, 4)
                }
            }

            VStack(spacing: 8) {
                TextField("Message", text: $draftBody)
                    .textFieldStyle(.roundedBorder)
                TextField("Image URL (optional)", text: $imageUrl)
                    .textFieldStyle(.roundedBorder)
                    .keyboardType(.URL)
                    .textInputAutocapitalization(.never)
                    .autocorrectionDisabled()
                Button("Send") {
                    Task { await send() }
                }
                .buttonStyle(.borderedProminent)
                .disabled(draftBody.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty && imageUrl.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty)
            }
            .padding()
        }
        .navigationTitle("Event Chat")
        .task {
            await refresh()
            pollTask = Task {
                while !Task.isCancelled {
                    try? await Task.sleep(for: .seconds(15))
                    await refresh()
                }
            }
        }
        .onDisappear {
            pollTask?.cancel()
        }
        .alert("Report message", isPresented: Binding(
            get: { reportMessage != nil },
            set: { if !$0 { reportMessage = nil } }
        )) {
            TextField("Reason (optional)", text: $reportReason)
            Button("Report") {
                if let message = reportMessage {
                    Task { await report(message) }
                }
            }
            Button("Cancel", role: .cancel) { reportMessage = nil }
        }
    }

    private func refresh() async {
        do {
            let response = try await EventChatRepository(httpClient: httpClient)
                .list(eventId: eventId, sinceId: latestId, instance: instance)
            let existingIds = Set(messages.map(\.id))
            messages.append(contentsOf: response.data.filter { !existingIds.contains($0.id) })
            messages.sort { $0.id < $1.id }
            latestId = response.meta.latestId
            errorMessage = nil
        } catch {
            errorMessage = error.localizedDescription
        }
    }

    private func send() async {
        do {
            try await EventChatRepository(httpClient: httpClient).post(
                eventId: eventId,
                body: draftBody.trimmingCharacters(in: .whitespacesAndNewlines),
                imageUrl: imageUrl.trimmingCharacters(in: .whitespacesAndNewlines),
                instance: instance
            )
            draftBody = ""
            imageUrl = ""
            await refresh()
        } catch {
            errorMessage = error.localizedDescription
        }
    }

    private func report(_ message: EventChatMessage) async {
        do {
            try await EventChatRepository(httpClient: httpClient).report(
                eventId: eventId,
                messageId: message.id,
                reason: reportReason,
                instance: instance
            )
            reportReason = ""
            reportMessage = nil
        } catch {
            errorMessage = error.localizedDescription
        }
    }

    private func delete(_ message: EventChatMessage) async {
        do {
            try await EventChatRepository(httpClient: httpClient).delete(
                eventId: eventId,
                messageId: message.id,
                instance: instance
            )
            messages.removeAll { $0.id == message.id }
        } catch {
            errorMessage = error.localizedDescription
        }
    }
}
