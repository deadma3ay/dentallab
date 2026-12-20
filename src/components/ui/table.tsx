"use client"

import * as React from "react"
import { openTableRecord } from "@/record-row"
import { ColumnScope, ColumnTools } from "@/column-settings"
import { cn } from "@/lib/utils"

const ColumnOrder = React.createContext<readonly number[]>([])
const ColumnSettings = React.createContext(false)
const TablePart = React.createContext('')

function Table({ className, columnsKey, ...props }: React.ComponentProps<"table"> & {columnsKey?: string}) {
  const id = React.useId().replace(/[^a-zA-Z0-9_-]/g, "")
  const columnSettings = Boolean(React.useContext(ColumnScope))
  const [node, setNode] = React.useState<HTMLTableElement | null>(null)
  const [order, setOrder] = React.useState<number[]>([])
  return (
    <div
      data-slot="table-container"
      className="relative w-full overflow-x-auto"
    >
      <ColumnTools table={node} revision={props.children} scopeName={columnsKey} id={id} setOrder={setOrder} />
      <ColumnSettings.Provider value={columnSettings}>
      <ColumnOrder.Provider value={order}>
        <table
          data-slot="table"
          data-column-grid={id}
          ref={setNode}
          className={cn("w-full caption-bottom text-sm", className)}
          {...props}
        />
      </ColumnOrder.Provider>
      </ColumnSettings.Provider>
    </div>
  )
}

function TableHeader({ className, ...props }: React.ComponentProps<"thead">) {
  return (
    <thead
      data-slot="table-header"
      className={cn("[&_tr]:border-b", className)}
      {...props}
    ><TablePart.Provider value="head">{props.children}</TablePart.Provider></thead>
  )
}

function TableBody({ className, ...props }: React.ComponentProps<"tbody">) {
  return (
    <tbody
      data-slot="table-body"
      className={cn("[&_tr:last-child]:border-0", className)}
      {...props}
    ><TablePart.Provider value="body">{props.children}</TablePart.Provider></tbody>
  )
}

function TableFooter({ className, ...props }: React.ComponentProps<"tfoot">) {
  return (
    <tfoot
      data-slot="table-footer"
      className={cn(
        "border-t bg-muted/50 font-medium [&>tr]:last:border-b-0",
        className
      )}
      {...props}
    />
  )
}

function TableRow({ className, children, ...props }: React.ComponentProps<"tr">) {
  const order = React.useContext(ColumnOrder)
  const showSettings = React.useContext(ColumnSettings)
  const part = React.useContext(TablePart)
  // Keep the original React keys when moving cells, including controls with focus.
  const cells = React.Children.toArray(children).map((child, index, list) =>
    React.isValidElement(child) && (child.type === TableHead || child.type === TableCell)
      ? React.cloneElement(child as React.ReactElement<Record<string, unknown>>, {
          "data-column-source": index + 1,
          "data-column-end": index === list.length - 1 ? "" : undefined,
        })
      : child
  )
  const regularCells = cells.length > 0 && cells.every(cell => React.isValidElement(cell) &&
    (cell.type === TableCell || cell.type === TableHead) && !(cell.props as {colSpan?: number}).colSpan)
  return (
    <tr
      data-slot="table-row"
      onClick={openTableRecord}
      className={cn(
        "border-b transition-colors hover:bg-muted/50 has-aria-expanded:bg-muted/50 data-[state=selected]:bg-muted",
        className
      )}
      {...props}
    >
      {order.length && order.length === cells.length ? order.map(i => cells[i]) : cells}
      {showSettings && regularCells && part === "head" && <th data-column-settings-cell="" aria-label="Настройки столбцов" />}
      {showSettings && regularCells && part === "body" && <td data-column-settings-cell="" aria-hidden="true" />}
    </tr>
  )
}

function TableHead({ className, ...props }: React.ComponentProps<"th">) {
  return (
    <th
      data-slot="table-head"
      className={cn(
        "h-10 px-2 text-left align-middle font-medium whitespace-nowrap text-foreground [&:has([role=checkbox])]:pr-0 [&>[role=checkbox]]:translate-y-[2px]",
        className
      )}
      {...props}
    />
  )
}

function TableCell({ className, ...props }: React.ComponentProps<"td">) {
  return (
    <td
      data-slot="table-cell"
      className={cn(
        "p-2 align-middle whitespace-nowrap [&:has([role=checkbox])]:pr-0 [&>[role=checkbox]]:translate-y-[2px]",
        className
      )}
      {...props}
    />
  )
}

function TableCaption({
  className,
  ...props
}: React.ComponentProps<"caption">) {
  return (
    <caption
      data-slot="table-caption"
      className={cn("mt-4 text-sm text-muted-foreground", className)}
      {...props}
    />
  )
}

export {
  Table,
  TableHeader,
  TableBody,
  TableFooter,
  TableHead,
  TableRow,
  TableCell,
  TableCaption,
}
