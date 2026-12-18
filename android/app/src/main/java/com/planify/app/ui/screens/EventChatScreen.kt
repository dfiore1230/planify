package com.planify.app.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.unit.dp
import coil.compose.SubcomposeAsyncImage
import com.planify.app.LocalInstanceStore
import com.planify.app.LocalRepositories
import com.planify.app.data.model.EventChatMessage
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

@Composable
fun EventChatScreen(eventId: String) {
    val instanceStore = LocalInstanceStore.current
    val repositories = LocalRepositories.current
    val instance = instanceStore.activeInstance()
    val scope = rememberCoroutineScope()

    var messages by remember { mutableStateOf<List<EventChatMessage>>(emptyList()) }
    var latestId by remember { mutableIntStateOf(0) }
    var body by remember { mutableStateOf("") }
    var imageUrl by remember { mutableStateOf("") }
    var errorMessage by remember { mutableStateOf<String?>(null) }
    var reportMessageId by remember { mutableIntStateOf(0) }
    var reportReason by remember { mutableStateOf("") }

    suspend fun refresh() {
        val active = instance ?: return
        try {
            val (incoming, latest) = repositories.eventChatRepository.list(eventId, latestId, active)
            if (incoming.isNotEmpty()) {
                val existingIds = messages.map { it.id }.toSet()
                messages = (messages + incoming.filter { it.id !in existingIds })
                    .sortedBy { it.id }
            }
            latestId = latest
            errorMessage = null
        } catch (e: Exception) {
            errorMessage = e.message
        }
    }

    LaunchedEffect(eventId, instance?.id) {
        refresh()
        while (true) {
            delay(15_000)
            refresh()
        }
    }

    Column(modifier = Modifier.fillMaxSize().padding(16.dp)) {
        Text("Event chat", style = MaterialTheme.typography.titleLarge)
        errorMessage?.let {
            Text(it, color = MaterialTheme.colorScheme.error, modifier = Modifier.padding(top = 8.dp))
        }

        LazyColumn(
            modifier = Modifier.weight(1f).fillMaxWidth(),
            verticalArrangement = Arrangement.spacedBy(8.dp)
        ) {
            items(messages, key = { it.id }) { message ->
                androidx.compose.material3.Card(modifier = Modifier.fillMaxWidth()) {
                    Column(modifier = Modifier.padding(12.dp)) {
                        Text(message.authorName ?: "User", style = MaterialTheme.typography.titleSmall)
                        message.body?.takeIf { it.isNotBlank() }?.let {
                            Text(it, modifier = Modifier.padding(top = 4.dp))
                        }
                        message.imageUrl?.takeIf { it.isNotBlank() }?.let {
                            SubcomposeAsyncImage(
                                model = it,
                                contentDescription = "Chat attachment",
                                loading = { Text("Loading image…") },
                                error = { Text("Image could not be loaded.") },
                                contentScale = ContentScale.Fit,
                                modifier = Modifier.fillMaxWidth().heightIn(max = 240.dp).padding(top = 4.dp)
                            )
                        }
                        Row(modifier = Modifier.padding(top = 8.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            TextButton(onClick = { reportMessageId = message.id }) { Text("Report") }
                            if (message.canDelete) {
                                TextButton(onClick = {
                                    scope.launch {
                                        val active = instance ?: return@launch
                                        try {
                                            repositories.eventChatRepository.delete(eventId, message.id, active)
                                            messages = messages.filterNot { it.id == message.id }
                                        } catch (e: Exception) {
                                            errorMessage = e.message
                                        }
                                    }
                                }) { Text("Delete") }
                            }
                        }
                    }
                }
            }
        }

        OutlinedTextField(
            value = body,
            onValueChange = { body = it },
            label = { Text("Message") },
            modifier = Modifier.fillMaxWidth()
        )
        OutlinedTextField(
            value = imageUrl,
            onValueChange = { imageUrl = it },
            label = { Text("Image URL (optional)") },
            modifier = Modifier.fillMaxWidth().padding(top = 8.dp)
        )
        Button(
            onClick = {
                scope.launch {
                    val active = instance ?: return@launch
                    try {
                        repositories.eventChatRepository.post(eventId, body, imageUrl, active)
                        body = ""
                        imageUrl = ""
                        refresh()
                    } catch (e: Exception) {
                        errorMessage = e.message
                    }
                }
            },
            modifier = Modifier.fillMaxWidth().padding(top = 8.dp),
            enabled = body.isNotBlank() || imageUrl.isNotBlank()
        ) {
            Text("Send")
        }
    }

    if (reportMessageId > 0) {
        AlertDialog(
            onDismissRequest = { reportMessageId = 0 },
            title = { Text("Report message") },
            text = {
                OutlinedTextField(
                    value = reportReason,
                    onValueChange = { reportReason = it },
                    label = { Text("Reason (optional)") },
                    modifier = Modifier.fillMaxWidth()
                )
            },
            confirmButton = {
                TextButton(onClick = {
                    scope.launch {
                        val active = instance ?: return@launch
                        try {
                            repositories.eventChatRepository.report(eventId, reportMessageId, reportReason, active)
                            reportMessageId = 0
                            reportReason = ""
                        } catch (e: Exception) {
                            errorMessage = e.message
                        }
                    }
                }) { Text("Report") }
            },
            dismissButton = {
                TextButton(onClick = { reportMessageId = 0 }) { Text("Cancel") }
            }
        )
    }
}
