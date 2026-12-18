package com.planify.app.ui.theme

import androidx.compose.ui.graphics.Color

internal fun contrastRatio(foreground: Color, background: Color): Double {
    fun luminance(color: Color): Double {
        fun channel(value: Float): Double {
            val channel = value.toDouble()
            return if (channel <= 0.03928) channel / 12.92 else
                java.lang.Math.pow((channel + 0.055) / 1.055, 2.4)
        }

        val red = channel(color.red)
        val green = channel(color.green)
        val blue = channel(color.blue)
        return 0.2126 * red + 0.7152 * green + 0.0722 * blue
    }

    val lighter = maxOf(luminance(foreground), luminance(background))
    val darker = minOf(luminance(foreground), luminance(background))
    return (lighter + 0.05) / (darker + 0.05)
}

internal fun contrastingForeground(background: Color): Color {
    val black = Color.Black
    val white = Color.White
    return if (contrastRatio(black, background) >= contrastRatio(white, background)) black else white
}
