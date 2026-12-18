package com.planify.app.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Edit
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.navigation.NavController
import com.planify.app.LocalInstanceStore
import com.planify.app.LocalRepositories
import com.planify.app.data.model.VenueDetail
import com.planify.app.ui.components.MobileErrorState
import com.planify.app.ui.components.MobileLoadingState
import com.planify.app.ui.components.PlanifyListCard

@Composable
fun VenueDetailScreen(navController: NavController, venueId: Int, canManageResources: Boolean = false) {
    val instanceStore = LocalInstanceStore.current
    val repositories = LocalRepositories.current
    val instance = instanceStore.activeInstance()

    var venue by remember { mutableStateOf<VenueDetail?>(null) }
    var isLoading by remember { mutableStateOf(false) }
    var errorMessage by remember { mutableStateOf<String?>(null) }
    var retryCount by remember { mutableIntStateOf(0) }

    LaunchedEffect(instance?.id, venueId, retryCount) {
        if (instance == null) return@LaunchedEffect
        isLoading = true
        try {
            venue = repositories.venueRepository.fetch(venueId, instance)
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
        if (isLoading && venue == null) {
            MobileLoadingState(message = "Loading venue...")
        } else if (errorMessage != null && venue == null) {
            MobileErrorState(
                message = errorMessage ?: "Unknown error",
                onRetry = { retryCount++ }
            )
        } else {
            val venueValue = venue
            if (venueValue != null) {
                PlanifyListCard {
                    Text(venueValue.name, style = MaterialTheme.typography.headlineSmall)
                    Text(venueValue.displayAddress, modifier = Modifier.padding(top = 8.dp))
                }

                if (canManageResources) {
                    Row(modifier = Modifier.padding(top = 16.dp), horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                        Button(onClick = { navController.navigate("venues/edit/${venueValue.id}") }) {
                            Icon(Icons.Filled.Edit, contentDescription = null)
                            Text("Edit", modifier = Modifier.padding(start = 8.dp))
                        }
                    }
                }
            }
        }
    }
}
