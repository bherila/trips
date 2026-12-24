import { Autocomplete as AutocompletePrimitive } from "@base-ui/react/autocomplete"
import * as React from "react"

import { cn } from "@/lib/utils"

const Autocomplete = AutocompletePrimitive.Root

function AutocompleteInput({
  ...props
}: React.ComponentProps<typeof AutocompletePrimitive.Input>) {
  return <AutocompletePrimitive.Input data-slot="autocomplete-input" {...props} />
}

type AutocompleteContentProps = React.ComponentProps<
  typeof AutocompletePrimitive.Popup
> & {
  /** Where to put it: inside the dialog, when the input is in one. */
  container?: HTMLElement | null
}

/** Hidden while there is nothing to choose. */
function AutocompleteContent({
  className,
  container,
  ...props
}: AutocompleteContentProps) {
  return (
    <AutocompletePrimitive.Portal container={container ?? undefined}>
      <AutocompletePrimitive.Positioner
        align="start"
        className="z-50 outline-none data-[empty]:hidden"
        collisionPadding={8}
        positionMethod="fixed"
        sideOffset={4}
      >
        <AutocompletePrimitive.Popup
          data-slot="autocomplete-content"
          className={cn(
            "bg-popover text-popover-foreground max-h-[min(var(--available-height),18rem)] max-w-[var(--available-width)] min-w-[var(--anchor-width)] overflow-x-hidden overflow-y-auto overscroll-contain rounded-md border shadow-md data-[empty]:hidden",
            className
          )}
          {...props}
        />
      </AutocompletePrimitive.Positioner>
    </AutocompletePrimitive.Portal>
  )
}

function AutocompleteList({
  className,
  ...props
}: React.ComponentProps<typeof AutocompletePrimitive.List>) {
  return (
    <AutocompletePrimitive.List
      data-slot="autocomplete-list"
      className={cn("p-1", className)}
      {...props}
    />
  )
}

function AutocompleteGroup({
  ...props
}: React.ComponentProps<typeof AutocompletePrimitive.Group>) {
  return <AutocompletePrimitive.Group data-slot="autocomplete-group" {...props} />
}

function AutocompleteLabel({
  className,
  ...props
}: React.ComponentProps<typeof AutocompletePrimitive.GroupLabel>) {
  return (
    <AutocompletePrimitive.GroupLabel
      data-slot="autocomplete-label"
      className={cn("text-muted-foreground px-2 py-1.5 text-xs", className)}
      {...props}
    />
  )
}

const AutocompleteCollection = AutocompletePrimitive.Collection

function AutocompleteItem({
  className,
  ...props
}: React.ComponentProps<typeof AutocompletePrimitive.Item>) {
  return (
    <AutocompletePrimitive.Item
      data-slot="autocomplete-item"
      className={cn(
        "data-[highlighted]:bg-accent data-[highlighted]:text-accent-foreground cursor-default rounded-sm px-2 py-1.5 text-sm outline-hidden select-none",
        className
      )}
      {...props}
    />
  )
}

export {
  Autocomplete,
  AutocompleteCollection,
  AutocompleteContent,
  AutocompleteGroup,
  AutocompleteInput,
  AutocompleteItem,
  AutocompleteLabel,
  AutocompleteList,
}
