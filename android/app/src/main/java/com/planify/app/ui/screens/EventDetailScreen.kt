package com.planify.app.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Edit
import androidx.compose.material.icons.filled.QrCodeScanner
import androidx.compose.material.icons.filled.Chat
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.unit.dp
import androidx.navigation.NavController
import coil.compose.SubcomposeAsyncImage
import com.planify.app.LocalAppSettings
import com.planify.app.LocalInstanceStore
import com.planify.app.LocalRepositories
import com.planify.app.data.model.Event
import com.planify.app.util.DateFormatters
import com.planify.app.util.buildAbsoluteUrl
import com.planify.app.ui.components.MobileErrorState
import com.planify.app.ui.components.MobileLoadingState
import com.planify.app.ui.components.PlanifyListCard
import kotlinx.coroutines.launch

@Composable
fun EventDetailScreen(navController: NavController, eventId: String) {
    val instanceStore = LocalInstanceStore.current
    val repositories = LocalRepositories.current
    val appSettings = LocalAppSettings.current
    val instance = instanceStore.activeInstance()

    var event by remember { mutableStateOf<Event?>(null) }
    var isLoading by remember { mutableStateOf(false) }
    var errorMessage by remember { mutableStateOf<String?>(null) }
    var isCloning by remember { mutableStateOf(false) }
    var showCloneConfirm by remember { mutableStateOf(false) }
    var retryCount by remember { mutableIntStateOf(0) }
    val scope = rememberCoroutineScope()

    LaunchedEffect(instance?.id, eventId, retryCount) {
        if (instance == null) return@LaunchedEffect
        isLoading = true
        try {
            event = repositories.eventRepository.getEvent(eventId, instance)
            errorMessage = null
        } catch (e: Exception) {
            errorMessage = e.message
        } finally {
            isLoading = false
        }
    }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp)
    ) {
        if (isLoading && event == null) {
            MobileLoadingState(message = "Loading event...")
        } else if (errorMessage != null && event == null) {
            MobileErrorState(
                message = errorMessage ?: "Unknown error",
                onRetry = { retryCount++ }
            )
        } else {
            val eventValue = event
            if (eventValue != null) {
                PlanifyListCard {
                    val flyer = eventValue.flyerImageUrl?.takeIf { it.isNotBlank() }
                    if (flyer != null && instance != null) {
                        SubcomposeAsyncImage(
                            model = buildAbsoluteUrl(instance.baseUrl, flyer),
                            contentDescription = null,
                            contentScale = ContentScale.Crop,
                            modifier = Modifier.fillMaxWidth().height(200.dp)
                                .clip(RoundedCornerShape(12.dp))
                        )
                    }
                    Text(
                        eventValue.name,
                        style = MaterialTheme.typography.headlineMedium.copy(fontFamily = FontFamily.Serif),
                        modifier = Modifier.padding(top = 12.dp)
                    )
                    Text(
                        DateFormatters.formatDisplay(eventValue.startAt, appSettings.timeZoneId),
                        modifier = Modifier.padding(top = 8.dp)
                    )
                    Text(
                        "Venue: ${eventValue.venueDisplayDescription}",
                        modifier = Modifier.padding(top = 4.dp)
                    )
                    eventValue.description?.let {
                        Text(it, modifier = Modifier.padding(top = 12.dp))
                    }
                }

                Column(
                    modifier = Modifier.fillMaxWidth().padding(top = 16.dp),
                    verticalArrangement = Arrangement.spacedBy(8.dp)
                ) {
                    if (eventValue.canScan) {
                        Button(
                            onClick = { navController.navigate("scanner/${eventValue.id}") },
                            modifier = Modifier.fillMaxWidth()
                        ) {
                            Icon(Icons.Filled.QrCodeScanner, contentDescription = null)
                            Text("Scan tickets", modifier = Modifier.padding(start = 8.dp))
                        }
                    }
                    OutlinedButton(
                        onClick = { navController.navigate("events/chat/${eventValue.id}") },
                        modifier = Modifier.fillMaxWidth()
                    ) {
                        Icon(Icons.Filled.Chat, contentDescription = null)
                        Text("Chat", modifier = Modifier.padding(start = 8.dp))
                    }
                    if (eventValue.canClone) {
                        OutlinedButton(
                            onClick = { showCloneConfirm = true },
                            modifier = Modifier.fillMaxWidth(),
                            enabled = !isCloning
                        ) {
                            Text(if (isCloning) "Cloning..." else "Clone")
                        }
                    }
                    if (eventValue.canEdit) {
                        OutlinedButton(
                            onClick = { navController.navigate("events/edit/${eventValue.id}") },
                            modifier = Modifier.fillMaxWidth()
                        ) {
                            Icon(Icons.Filled.Edit, contentDescription = null)
                            Text("Edit", modifier = Modifier.padding(start = 8.dp))
                        }
                    }
                    if (errorMessage != null) {
                        Text(
                            "Unable to update event: $errorMessage",
                            color = MaterialTheme.colorScheme.error
                        )
                    }
                }
            }
        }
    }

    if (showCloneConfirm) {
        AlertDialog(
            onDismissRequest = { showCloneConfirm = false },
            title = { Text("Clone event") },
            text = { Text("Create a draft copy. Sales, attendees, and check-ins will not be copied.") },
            confirmButton = {
                Button(onClick = {
                    showCloneConfirm = false
                    val activeInstance = instance
                    val displayedEventId = event?.id
                    if (activeInstance != null && displayedEventId != null) {
                        scope.launch {
                            isCloning = true
                            try {
                                val cloned = repositories.eventRepository.cloneEvent(displayedEventId, activeInstance)
                                event = cloned
                                errorMessage = null
                            } catch (e: Exception) {
                                errorMessage = e.message
                            } finally {
                                isCloning = false
                            }
                        }
                    }
                }) {
                    Text("Clone")
                }
            },
            dismissButton = {
                Button(onClick = { showCloneConfirm = false }) {
                    Text("Cancel")
                }
            }
        )
    }
}
