package com.planify.app.data.model

data class EventChatMessage(
    val id: Int,
    val body: String?,
    val imageUrl: String?,
    val createdAt: String?,
    val authorId: String?,
    val authorName: String?,
    val canDelete: Boolean
)
